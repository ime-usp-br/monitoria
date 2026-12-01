<?php

namespace App\Services\Replicado;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;
use Uspdev\Replicado\DB as ReplicadoDb;
use Uspdev\Replicado\Pessoa;

/**
 * Porta única de acesso ao Replicado (DEC-12/TEC-10, DOS-004/INV-011/DTC-001).
 *
 * - timeout curto e retry limitado;
 * - cache positivo curto apenas de resultados bem-sucedidos;
 * - cache negativo e circuit breaker de janela curta para indisponibilidade;
 * - erros retornam ReplicadoResult::unavailable, sem die()/exit;
 * - em testes/E2E usa o pacote (substituído por stubs/fake); em runtime usa
 *   conexão PDO própria com timeout, conexão resetada a cada falha;
 * - `rows()`/`row()` não convertem indisponibilidade em lista vazia: falham
 *   fechado com ReplicadoUnavailableException.
 */
class ReplicadoService
{
    private const CIRCUIT_KEY = 'replicado:circuit_open';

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
     * Atalho legado para models.
     *
     * Retorna [] apenas quando a fonte respondeu sem resultados. Indisponibilidade
     * lança ReplicadoUnavailableException para que escrita dependente falhe fechada.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ReplicadoUnavailableException
     */
    public function rows(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): array
    {
        $result = $this->fetchAll($sql, $params, $cacheKey, $ttl);

        if ($result->isUnavailable()) {
            throw ReplicadoUnavailableException::fromResult($result);
        }

        return $result->isOk() ? (array) $result->data : [];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ReplicadoUnavailableException
     */
    public function row(string $sql, array $params = [], ?string $cacheKey = null, ?int $ttl = null): array
    {
        $result = $this->fetch($sql, $params, $cacheKey, $ttl);

        if ($result->isUnavailable()) {
            throw ReplicadoUnavailableException::fromResult($result);
        }

        return $result->isOk() ? (array) $result->data : [];
    }

    /**
     * Dados de uma pessoa como DTO tipado; distingue indisponível de inexistente.
     */
    public function pessoa(?string $codpes): ReplicadoResult
    {
        if ($codpes === null || $codpes === '') {
            return ReplicadoResult::notFound();
        }

        if ($this->usesPackage()) {
            try {
                $nome = Pessoa::obterNome($codpes);

                // O pacote devolve [] (e não null) quando o codpes não existe;
                // PessoaData só aceita string, então normalizamos para notFound.
                if (! is_string($nome) || trim($nome) === '') {
                    return ReplicadoResult::notFound();
                }

                return ReplicadoResult::ok(PessoaData::fromRow(['codpes' => $codpes, 'nompes' => $nome]));
            } catch (Throwable $exception) {
                Log::warning('Replicado indisponível ao obter nome.', ['error' => $exception->getMessage()]);

                return ReplicadoResult::unavailable($exception->getMessage());
            }
        }

        $result = $this->fetch(
            'SELECT P.codpes, P.nompesttd AS nompes FROM PESSOA AS P WHERE P.codpes = convert(INT, :codpes)',
            ['codpes' => $codpes],
            'replicado:pessoa:'.$codpes,
            900
        );

        if (! $result->isOk()) {
            return $result;
        }

        return ReplicadoResult::ok(PessoaData::fromRow((array) $result->data));
    }

    public function pessoaName(?string $codpes): ?string
    {
        if ($codpes === null || $codpes === '') {
            return null;
        }

        $result = $this->pessoa($codpes);

        if ($result->isUnavailable()) {
            Log::warning('Replicado indisponível ao obter nome.', ['error' => $result->error]);

            return null;
        }

        if (! $result->isOk() || ! $result->data instanceof PessoaData) {
            return null;
        }

        return $result->data->nomeExibicao();
    }

    /**
     * @return array<int, string>
     */
    public function pessoaVinculos(?string $codpes): array
    {
        if ($codpes === null || $codpes === '') {
            return [];
        }

        if ($this->usesPackage()) {
            try {
                return (array) Pessoa::vinculos($codpes);
            } catch (Throwable $exception) {
                Log::warning('Replicado indisponível ao obter vínculos.', ['error' => $exception->getMessage()]);

                return [];
            }
        }

        $result = $this->fetchAll(
            'SELECT L.tipvinext, L.nomfnc, L.nomset, L.sglclgund FROM LOCALIZAPESSOA AS L'
                .' WHERE L.codpes = convert(INT, :codpes)',
            ['codpes' => $codpes],
            'replicado:localizapessoa:'.$codpes,
            900
        );

        if (! $result->isOk()) {
            Log::warning('Replicado indisponível ao obter vínculos.', ['error' => $result->error]);

            return [];
        }

        $vinculos = [];
        foreach ((array) $result->data as $row) {
            $partes = array_filter([
                $row['tipvinext'] ?? null,
                $row['nomfnc'] ?? null,
                $row['nomset'] ?? null,
                $row['sglclgund'] ?? null,
            ], static fn ($value): bool => $value !== null && $value !== '');

            $vinculo = trim(implode(' - ', $partes));
            if ($vinculo !== '' && ! in_array($vinculo, $vinculos, true)) {
                $vinculos[] = $vinculo;
            }
        }

        return $vinculos;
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

    /**
     * União dos papéis de todos os vínculos ativos (INV-010/RGN-016).
     *
     * @param  array<int, VinculoData>  $vinculos
     * @return array<int, string>
     */
    public function rolesForVinculos(array $vinculos): array
    {
        return VinculoData::unionRoles($vinculos);
    }

    private function execute(string $mode, string $sql, array $params, ?string $cacheKey, ?int $ttl): ReplicadoResult
    {
        $ttl ??= (int) config('replicado.cache_ttl', 600);
        if (app()->environment('testing')) {
            // Stubs/fakes são reconfigurados a cada teste: cache positivo atrapalharia.
            $ttl = 0;
        }

        $negativeTtl = max(0, (int) config('replicado.negative_ttl', 30));
        $cacheKey = $cacheKey !== null ? 'replicado:'.sha1($cacheKey.'|'.$sql.'|'.json_encode($params)) : null;
        $negativeKey = $cacheKey !== null ? $cacheKey.':negative' : null;

        if ($negativeTtl > 0 && (bool) Cache::get(self::CIRCUIT_KEY, false)) {
            return ReplicadoResult::unavailable('circuito aberto após indisponibilidade recente.');
        }

        if ($cacheKey !== null && $ttl > 0) {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return ReplicadoResult::ok($cached);
            }
        }

        if ($negativeKey !== null && $negativeTtl > 0 && (bool) Cache::get($negativeKey, false)) {
            return ReplicadoResult::unavailable('cache negativo: indisponibilidade recente.');
        }

        $result = $this->run($mode, $sql, $params);

        if ($result->isOk()) {
            if ($cacheKey !== null && $ttl > 0) {
                Cache::put($cacheKey, $result->data, $ttl);
            }
            if ($negativeKey !== null) {
                Cache::forget($negativeKey);
            }
        } elseif ($result->isUnavailable() && $negativeTtl > 0) {
            if ($negativeKey !== null) {
                Cache::put($negativeKey, true, $negativeTtl);
            }
            Cache::put(self::CIRCUIT_KEY, true, $negativeTtl);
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

                // Descarta a conexão possivelmente morta: o próximo retry/tentativa
                // abre uma conexão nova em vez de reutilizar um socket quebrado.
                self::$pdo = null;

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
            PDO::ATTR_PERSISTENT => false,
        ]);
    }
}
