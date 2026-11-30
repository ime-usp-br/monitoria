<?php

namespace App\Services\Reports;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Cache de PDF por semestre com trava contra geração concorrente (DEC-15).
 *
 * A chave é versionada por evento (observer de SchoolTerm/SchoolClass/
 * Selection/Course/Enrollment/Requisition) e por hash dos artefatos de
 * renderização (templates LaTeX, script Python e configurações), de modo que
 * um PDF antigo nunca seja servido como atual (INV-008/DTC-002).
 */
class ReportPdfCache
{
    public const TYPES = ['internal', 'external'];

    /**
     * Tentativas de regeneração quando os dados do período mudam durante a
     * geração. Evita fixar um PDF antigo sob a chave dos dados novos
     * (FIS-001/CTN-028/INV-008).
     */
    public const MAX_REGENERATION_ATTEMPTS = 3;

    /**
     * A trava de geração precisa expirar antes do `request_terminate_timeout`
     * do PHP-FPM (60s). Se o worker for encerrado de forma anômala, o lock
     * expira sozinho e não permanece preso além desse limite (DTC-002).
     */
    public const LOCK_TTL_SECONDS = 50;

    /**
     * Espera máxima pela trava, também abaixo do timeout do FPM.
     */
    public const LOCK_WAIT_SECONDS = 50;

    /**
     * Artefatos cujo conteúdo altera o PDF gerado. Qualquer mudança aqui
     * invalida a chave de cache vigente.
     */
    public const ARTIFACT_PATHS = [
        'resources/views/reports/latex.blade.php',
        'resources/views/reports/latex-external.blade.php',
        'app/Scripts/Python/create_graphs.py',
        'config/laratex.php',
        'config/monitoria.php',
    ];

    public function isValid(int $termId, string $type = 'internal', ?string $scope = null): bool
    {
        return Cache::has($this->cacheKey($termId, $type, null, $scope)) && File::exists($this->pdfPath($termId, $type, $scope));
    }

    public function read(int $termId, string $type = 'internal', ?string $scope = null): ?string
    {
        if (! $this->isValid($termId, $type, $scope)) {
            return null;
        }

        $content = File::get($this->pdfPath($termId, $type, $scope));
        $expected = Cache::get($this->cacheKey($termId, $type, null, $scope));

        if (is_string($expected) && ! hash_equals($expected, hash('sha256', $content))) {
            return null;
        }

        return $content;
    }

    /**
     * Gera e grava o PDF sob a chave do estado vigente no início da geração.
     *
     * O observer de invalidação não adquire a trava de geração; por isso o
     * fingerprint é recapturado após o callback. Se o estado mudou no meio da
     * geração, o conteúdo é descartado (não cacheado) e regenerado, de modo
     * que um PDF gerado com dados antigos nunca seja gravado sob a chave dos
     * dados novos (FIS-001). Após o limite de tentativas, o conteúdo é
     * devolvido sem ser cacheado — nunca fixado como atual.
     *
     * @param  callable(): string  $callback
     */
    public function remember(int $termId, string $type, callable $callback, ?string $scope = null): string
    {
        $cached = $this->read($termId, $type, $scope);
        if ($cached !== null) {
            return $cached;
        }

        $lockKey = 'report:pdf:'.$termId.':'.$type.($scope !== null ? ':'.$scope : '');
        $lock = Cache::lock($lockKey, self::LOCK_TTL_SECONDS);

        // O lock é adquirido e liberado explicitamente no finally para que
        // uma exceção no callback não deixe a trava presa até o TTL.
        $lock->block(self::LOCK_WAIT_SECONDS);

        try {
            $cached = $this->read($termId, $type, $scope);
            if ($cached !== null) {
                return $cached;
            }

            $content = '';

            for ($attempt = 1; $attempt <= self::MAX_REGENERATION_ATTEMPTS; $attempt++) {
                $fingerprint = $this->hashFor($termId);

                $content = $callback();

                if (hash_equals($fingerprint, $this->hashFor($termId))) {
                    $this->store($termId, $type, $content, $fingerprint, $scope);

                    return $content;
                }
            }

            return $content;
        } finally {
            $lock->release();
        }
    }

    /**
     * Grava o PDF sob a chave do fingerprint informado (o estado em que o
     * conteúdo foi gerado), e não sob o estado do instante da gravação. Assim
     * uma mudança concorrente entre a geração e o store produz uma chave que
     * falha o `isValid()` vigente e força nova geração.
     */
    public function store(int $termId, string $type, string $content, ?string $fingerprint = null, ?string $scope = null): void
    {
        $hash = $fingerprint ?? $this->hashFor($termId);

        $path = $this->pdfPath($termId, $type, $scope);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);
        File::put($path.'.sha256', hash('sha256', $content));

        Cache::forever($this->cacheKey($termId, $type, $hash, $scope), hash('sha256', $content));
    }

    public function invalidate(int $termId): void
    {
        foreach (self::TYPES as $type) {
            Cache::forget($this->cacheKey($termId, $type));
            File::delete([
                $this->pdfPath($termId, $type),
                $this->pdfPath($termId, $type).'.sha256',
            ]);
        }
    }

    public function cacheKey(int $termId, string $type = 'internal', ?string $hash = null, ?string $scope = null): string
    {
        return 'report:'.$type.':'.$termId.':'.($hash ?? $this->hashFor($termId))
            .($scope !== null ? ':'.$scope : '');
    }

    /**
     * Caminho determinístico do artefato de uma geração assíncrona.
     *
     * O nome incorpora o fingerprint vigente (dados + templates + script +
     * configuração). Um retry do job reescreve exatamente o mesmo caminho
     * enquanto o estado não mudar; um estado novo produz outro caminho, de
     * modo que o arquivo antigo nunca é servido como atual (DTC-002/INV-008).
     */
    public function generationPath(int $termId, string $type = 'internal', ?string $scope = null): string
    {
        return 'reports/generations/'.$type.'-'.$termId.'-'.$this->hashFor($termId)
            .($scope !== null ? '-'.$scope : '').'.pdf';
    }

    public function hashFor(int $termId): string
    {
        $fingerprints = [
            $this->fingerprint(SchoolTerm::whereKey($termId)),
            $this->fingerprint(SchoolClass::where('school_term_id', $termId)),
            $this->fingerprint(Selection::where('school_term_id', $termId)),
            $this->fingerprint(Course::where('schoolterm_id', $termId)),
            $this->fingerprint(Enrollment::whereIn(
                'school_class_id',
                SchoolClass::where('school_term_id', $termId)->select('id')
            )),
            $this->fingerprint(Requisition::whereIn(
                'school_class_id',
                SchoolClass::where('school_term_id', $termId)->select('id')
            )),
            $this->artifactsHash(),
        ];

        return hash('sha256', implode('|', $fingerprints));
    }

    /**
     * Hash do conjunto de artefatos de renderização (templates, script Python
     * e configurações). Arquivo ausente também compõe o hash, com marcador
     * explícito, para que remover um artefato invalide a chave.
     */
    public function artifactsHash(): string
    {
        $fingerprints = [];

        foreach ($this->artifactFiles() as $path) {
            $fingerprints[] = $path.'='.(File::exists($path) ? hash_file('sha256', $path) : 'missing');
        }

        return hash('sha256', implode('|', $fingerprints));
    }

    /**
     * @return array<int, string> caminhos absolutos dos artefatos
     */
    protected function artifactFiles(): array
    {
        return array_map(fn (string $path) => base_path($path), self::ARTIFACT_PATHS);
    }

    /**
     * Fingerprint de uma entidade do período combinando quantidade e último
     * `updated_at`; a contagem garante que uma nova linha mude a chave mesmo
     * quando criada no mesmo segundo de outra.
     */
    private function fingerprint($query): string
    {
        $row = $query->selectRaw('COUNT(*) as aggregate_count, MAX(updated_at) as aggregate_updated_at')->first();

        return implode(':', [
            (string) ($row->aggregate_count ?? 0),
            (string) ($row->aggregate_updated_at ?? ''),
        ]);
    }

    private function pdfPath(int $termId, string $type, ?string $scope = null): string
    {
        $suffix = $type === 'internal' ? '' : '-'.$type;

        return storage_path('app/reports/'.$termId.$suffix.($scope !== null ? '-'.$scope : '').'.pdf');
    }
}
