<?php

namespace App\Services\Replicado;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;
use Uspdev\Replicado\DB as ReplicadoDb;
use Uspdev\Replicado\Pessoa;

/**
 * Porta única de acesso ao Replicado (DEC-12/TEC-10).
 *
 * - timeout curto e retry limitado;
 * - cache curto apenas de resultados bem-sucedidos;
 * - erros retornam ReplicadoResult::unavailable, sem die()/exit;
 * - em testes/E2E usa o pacote (que é substituído por stubs/fake); em runtime
 *   usa uma conexão PDO própria com timeout, evitando o die() do pacote.
 */
class ReplicadoService
{
    private static ?PDO $pdo = null;

    public function fetchAll(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): ReplicadoResult
    {
        return $this->execute('fetchAll', $sql, $params, $cacheKey, $ttl);
    }

    public function fetch(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): ReplicadoResult
    {
        return $this->execute('fetch', $sql, $params, $cacheKey, $ttl);
    }

    /**
     * Conveniência para models: devolve [] quando o Replicado está fora.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): array
    {
        $result = $this->fetchAll($sql, $params, $cacheKey, $ttl);

        return $result->isOk() ? (array) $result->data : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): array
    {
        $result = $this->fetch($sql, $params, $cacheKey, $ttl);

        return $result->isOk() ? (array) $result->data : [];
    }

    public function pessoaName(?string $codpes): ?string
    {
        if ($codpes === null || $codpes === '') {
            return null;
        }

        try {
            return Pessoa::obterNome($codpes);
        } catch (Throwable $exception) {
            Log::warning('Replicado indisponível ao obter nome.', ['codpes' => $codpes, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * @return array<int, string>
     */
    public function pessoaVinculos(?string $codpes): array
    {
        if ($codpes === null || $codpes === '') {
            return [];
        }

        try {
            return (array) Pessoa::vinculos($codpes);
        } catch (Throwable $exception) {
            Log::warning('Replicado indisponível ao obter vínculos.', ['codpes' => $codpes, 'error' => $exception->getMessage()]);

            return [];
        }
    }

    public function vinculos(string $codpes): ReplicadoResult
    {
        $sql = 'SELECT VP.tipvin, VP.dtafimvin, VP.tipfnc, VP.dtainivin'
            .' FROM VINCULOPESSOAUSP AS VP'
            .' WHERE VP.codpes = :codpes';

        $result = $this->fetchAll($sql, ['codpes' => $codpes], 'replicado:vinculos:'.$codpes, 900);

        if (! $result->isOk()) {
            return $result;
        }

        $vinculos = array_map(fn (array $row) => new VinculoData($row), (array) $result->data);

        return $vinculos === [] ? ReplicadoResult::notFound() : ReplicadoResult::ok($vinculos);
    }

    /**
     * Escolhe o vínculo ativo mais recente; se não houver ativo, o mais recente
     * encerrado (para não manter papel de ex-aluno indefinidamente).
     *
     * @param  array<int, VinculoData>  $vinculos
     */
    public function mostRecentVinculo(array $vinculos): ?VinculoData
    {
        if ($vinculos === []) {
            return null;
        }

        $ativos = array_values(array_filter($vinculos, fn (VinculoData $v) => $v->isAtivo()));
        $pool = $ativos !== [] ? $ativos : $vinculos;

        usort($pool, function (VinculoData $a, VinculoData $b): int {
            $aDate = $a->dtainivin()?->getTimestamp() ?? 0;
            $bDate = $b->dtainivin()?->getTimestamp() ?? 0;

            return $bDate <=> $aDate;
        });

        return $pool[0];
    }

    /**
     * @return array<int, string>
     */
    public function rolesForVinculo(?VinculoData $vinculo): array
    {
        return $vinculo?->roles() ?? [];
    }

    private function execute(string $mode, string $sql, array $params, ?string $cacheKey, ?int $ttl): ReplicadoResult
    {
        $ttl ??= (int) config('replicado.cache_ttl', 600);
        if (app()->environment('testing')) {
            // Stubs/fakes são reconfigurados a cada teste: cache atrapalharia.
            $ttl = 0;
        }
        $cacheKey = $cacheKey !== null ? 'replicado:'.sha1($cacheKey.'|'.$sql.'|'.json_encode($params)) : null;

        if ($cacheKey !== null && $ttl > 0) {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return ReplicadoResult::ok($cached);
            }
        }

        $result = $this->run($mode, $sql, $params);

        if ($result->isOk() && $cacheKey !== null && $ttl > 0) {
            Cache::put($cacheKey, $result->data, $ttl);
        }

        return $result;
    }

    private function run(string $mode, string $sql, array $params): ReplicadoResult
    {
        $attempts = 1 + max(0, (int) config('replicado.retry', 1));
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                if ($this->usesPackage()) {
                    $data = $mode === 'fetch'
                        ? ReplicadoDb::fetch($sql, $params)
                        : ReplicadoDb::fetchAll($sql, $params);
                } else {
                    $data = $this->runPdo($mode, $sql, $params);
                }

                if ($data === false || $data === null) {
                    return $mode === 'fetch' ? ReplicadoResult::notFound() : ReplicadoResult::ok([]);
                }

                if ($mode === 'fetch') {
                    return $data === [] ? ReplicadoResult::notFound() : ReplicadoResult::ok($data);
                }

                return ReplicadoResult::ok((array) $data);
            } catch (Throwable $exception) {
                $lastError = $exception;
                Log::warning('Falha na consulta ao Replicado.', [
                    'attempt' => $attempt,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return ReplicadoResult::unavailable($lastError?->getMessage());
    }

    private function usesPackage(): bool
    {
        return app()->environment('testing');
    }

    /**
     * @return array<int, array<string, mixed>>|array<string, mixed>|false
     */
    private function runPdo(string $mode, string $sql, array $params): array|false
    {
        $pdo = $this->pdo();
        $statement = $pdo->prepare($sql);

        foreach ($params as $key => $value) {
            if (config('replicado.sybase', false) && is_string($value)) {
                $value = mb_convert_encoding($value, 'ISO-8859-1', 'UTF-8');
            }
            $statement->bindValue(':'.$key, $value);
        }

        $statement->execute();

        if ($mode === 'fetch') {
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            return $row === false ? [] : $row;
        }

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = (string) config('replicado.host');
        $port = (string) config('replicado.port', '5000');
        $database = (string) config('replicado.database');

        if ($host === '' || $database === '') {
            throw new \RuntimeException('Replicado não configurado (REPLICADO_HOST/REPLICADO_DATABASE).');
        }

        $dsn = "dblib:host={$host}:{$port};dbname={$database}";
        $timeout = max(1, (int) config('replicado.timeout', 5));

        return self::$pdo = new PDO($dsn, (string) config('replicado.username'), (string) config('replicado.password'), [
            PDO::ATTR_TIMEOUT => $timeout,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
