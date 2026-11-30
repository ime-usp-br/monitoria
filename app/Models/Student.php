<?php

namespace App\Models;

use App\Services\SchoolTermLocator;
use App\Services\Replicado\ReplicadoGateway;
use App\Enums\SelectionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Enrollment;
use App\Models\SchoolRecord;
use App\Models\Selection;
use App\Models\Recommendation;
use App\Models\Frequency;
use App\Models\Course;

class Student extends Model
{
    use HasFactory;

    protected $fillable = [
        'codpes',
        'nompes',
        'nome_social',
        'codema',
    ];

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function schoolrecords()
    {
        return $this->hasMany(SchoolRecord::class);
    }

    public function selections()
    {
        return $this->hasMany(Selection::class);
    }

    public function recommendations()
    {
        return $this->hasMany(Recommendation::class);
    }

    public function frequencies()
    {
        return $this->hasMany(Frequency::class);
    }

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function getNomeExibicaoAttribute(): ?string
    {
        return $this->nome_social ?: $this->nompes;
    }

    public function getNomAbrev()
    {
        $pattern = '/ de | do | dos | da | das | e /i';
        $nome = preg_replace($pattern,' ',$this->nompes);
        $nome = explode(' ', $nome);
        
        $nomes_meio = ' ';
        
        if(count($nome) > 2){
            for($x=1;$x<count($nome)-1;$x++){
                $nomes_meio .= $nome[$x][0].". ";
            }
        }
        
        $nomeabreviado = array_shift($nome).$nomes_meio.array_pop($nome);
        
        return $nomeabreviado;
    }

    public function hasSelectionInOpenSchoolTerm()
    {
        return $this->getSelectionFromOpenSchoolTerm() ? 1 : 0;
    }

    public function getSelectionFromOpenSchoolTerm()
    {
        $term = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$term){
            return null;
        }

        return $this->selections()->whereHas('schoolclass', function ($query) use ($term){
            return $query->whereBelongsTo($term);
        })->whereIn('sitatl', SelectionStatus::activeValues())->first();
    }

    public function getSchoolRecordFromOpenSchoolTerm()
    {
        $term = app(SchoolTermLocator::class)->forStage('inscricao');

        if(!$term){
            return null;
        }

        return $this->currentSchoolRecordForTerm($term);
    }

    /**
     * Versão vigente do histórico do aluno no período (RGN-019/CTN-029).
     * Versões anteriores ficam preservadas, mas nunca são usadas como atual.
     */
    public function currentSchoolRecordForTerm(SchoolTerm|int $term): ?SchoolRecord
    {
        $termId = $term instanceof SchoolTerm ? $term->getKey() : $term;

        return $this->schoolrecords()
            ->where('schoolterm_id', $termId)
            ->where('is_current', true)
            ->first();
    }

    public function hasEnrollmentInEnrollmentPeriod()
    {
        return $this->getEnrollmentsInEnrollmentPeriod()->isNotEmpty() ? 1 : 0;
    }

    public function getEnrollmentsInEnrollmentPeriod()
    {
        $term = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        if (! $term) {
            return $this->enrollments()->getRelated()->newCollection();
        }

        return $this->enrollments()
            ->whereHas('schoolclass', function ($query) use ($term) {
                return $query->whereBelongsTo($term);
            })
            ->where(function ($query) {
                $query->whereHas('disciplineRecords', fn ($query) => $query->where('vigente', 1))
                    ->orWhereDoesntHave('disciplineRecords');
            })
            ->get();
    }
    
    public static function getFromReplicadoByCodpes($codpes)
    {
        return app(ReplicadoGateway::class)->studentByCodpes((string) $codpes);
    }

    public static function getFromReplicadoByNompes($nompes)
    {
        return app(ReplicadoGateway::class)->studentByNompes((string) $nompes);
    }

    // Função usada para pegar o vinculo em determinado periodo, util para dados importados do sistema antigo 
    public function getVinculoFromReplicadoAtSchoolTerm(SchoolTerm $st)
    {
        return app(ReplicadoGateway::class)->studentVinculoAtSchoolTerm((string) $this->codpes, $st);
    }
}
