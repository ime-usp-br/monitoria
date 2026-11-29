<?php

namespace App\Observers;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Services\Reports\ReportPdfCache;
use Illuminate\Database\Eloquent\Model;

/**
 * Invalida o PDF cacheado do semestre quando seleções, turmas, cursos,
 * inscrições, solicitações ou o próprio período mudam (DEC-15).
 */
class ReportCacheObserver
{
    public function __construct(private ReportPdfCache $cache)
    {
    }

    public function saved(Model $model): void
    {
        $termId = $this->termId($model);

        if ($termId !== null) {
            $this->cache->invalidate($termId);
        }
    }

    public function deleted(Model $model): void
    {
        $this->saved($model);
    }

    private function termId(Model $model): ?int
    {
        if ($model instanceof SchoolTerm) {
            return (int) $model->getKey();
        }

        if ($model instanceof SchoolClass) {
            return $model->school_term_id !== null ? (int) $model->school_term_id : null;
        }

        if ($model instanceof Course) {
            return $model->schoolterm_id !== null ? (int) $model->schoolterm_id : null;
        }

        if ($model instanceof Selection) {
            return $model->school_term_id !== null
                ? (int) $model->school_term_id
                : ($model->schoolclass?->school_term_id !== null ? (int) $model->schoolclass->school_term_id : null);
        }

        if ($model instanceof Enrollment || $model instanceof Requisition) {
            $termId = SchoolClass::whereKey($model->school_class_id)->value('school_term_id');

            return is_numeric($termId) ? (int) $termId : null;
        }

        return null;
    }
}
