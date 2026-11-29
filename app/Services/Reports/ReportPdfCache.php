<?php

namespace App\Services\Reports;

use App\Models\Course;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Cache de PDF por semestre com trava contra geração concorrente (DEC-15).
 */
class ReportPdfCache
{
    public const TYPES = ['internal', 'external'];

    public function isValid(int $termId, string $type = 'internal'): bool
    {
        return Cache::has($this->cacheKey($termId, $type)) && File::exists($this->pdfPath($termId, $type));
    }

    public function read(int $termId, string $type = 'internal'): ?string
    {
        if (! $this->isValid($termId, $type)) {
            return null;
        }

        $content = File::get($this->pdfPath($termId, $type));
        $expected = Cache::get($this->cacheKey($termId, $type));

        if (is_string($expected) && ! hash_equals($expected, hash('sha256', $content))) {
            return null;
        }

        return $content;
    }

    /**
     * @param  callable(): string  $callback
     */
    public function remember(int $termId, string $type, callable $callback): string
    {
        $cached = $this->read($termId, $type);
        if ($cached !== null) {
            return $cached;
        }

        $lock = Cache::lock('report:pdf:'.$termId.':'.$type, 120);

        return $lock->block(120, function () use ($termId, $type, $callback) {
            $cached = $this->read($termId, $type);
            if ($cached !== null) {
                return $cached;
            }

            $content = $callback();
            $this->store($termId, $type, $content);

            return $content;
        });
    }

    public function store(int $termId, string $type, string $content): void
    {
        File::ensureDirectoryExists(dirname($this->pdfPath($termId, $type)));
        File::put($this->pdfPath($termId, $type), $content);
        File::put($this->pdfPath($termId, $type).'.sha256', hash('sha256', $content));

        Cache::forever($this->cacheKey($termId, $type), hash('sha256', $content));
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

    public function cacheKey(int $termId, string $type = 'internal'): string
    {
        return 'report:'.$type.':'.$termId.':'.$this->hashFor($termId);
    }

    public function hashFor(int $termId): string
    {
        $timestamps = [
            SchoolTerm::whereKey($termId)->max('updated_at'),
            SchoolClass::where('school_term_id', $termId)->max('updated_at'),
            Selection::where('school_term_id', $termId)->max('updated_at'),
            Course::where('schoolterm_id', $termId)->max('updated_at'),
        ];

        return hash('sha256', implode('|', array_map(fn ($value) => (string) $value, $timestamps)));
    }

    private function pdfPath(int $termId, string $type): string
    {
        $suffix = $type === 'internal' ? '' : '-'.$type;

        return storage_path('app/reports/'.$termId.$suffix.'.pdf');
    }
}
