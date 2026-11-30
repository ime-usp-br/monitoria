<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Student;
use App\Models\SchoolTerm;

class SchoolRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'schoolterm_id',
        'file_path',
        'version',
        'is_current',
    ];

    protected $casts = [
        'version' => 'integer',
        'is_current' => 'boolean',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class);
    }

    /**
     * Versão vigente do histórico (RGN-019/CTN-029). As versões anteriores
     * permanecem gravadas para retenção e consulta histórica.
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }
}
