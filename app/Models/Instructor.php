<?php

namespace App\Models;

use App\Services\Replicado\ReplicadoGateway;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\SchoolClass;
use App\Models\Department;
use App\Models\Requisition;

class Instructor extends Model
{
    use HasFactory;

    protected $fillable = [
        'codpes',
        'nompes',
        'nome_social',
        'codema',
        'department_id'
    ];

    public function schoolclasses()
    {
        return $this->belongsToMany(SchoolClass::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class, "department_id");
    }

    public function requisitions()
    {
        return $this->hasMany(Requisition::class);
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

    public function getRequests()
    {
        $requests = [];
        foreach($this->schoolclasses as $schoolclass){
            if($schoolclass->requisition){
                array_push($requests, $schoolclass->requisition);
            }
        }
        return $requests;
    }

    public function hasRequestsInCurrentSchoolTerm()
    {
        foreach($this->schoolclasses as $schoolclass){
            if($schoolclass->isSchoolTermOpen()){
                if($schoolclass->requisition){
                    return true;
                }
            }
        }
        return false;
    }

    public function getRequestsInCurrentSchoolTerm()
    {
        $requests = [];
        foreach($this->schoolclasses as $schoolclass){
            if($schoolclass->isSchoolTermOpen()){
                if($schoolclass->requisition){
                    array_push($requests, $schoolclass->requisition);
                }
            }
        }
        return $requests;
    }

    /**
     * Tratamento neutro, sem consultar sexo no Replicado (DEC-16).
     */
    public function getPronounTreatment()
    {
        return 'Docente ';
    }

    public static function getFromReplicadoBySchoolClass($schoolclass)
    {
        return app(ReplicadoGateway::class)->instructorsBySchoolClass($schoolclass);
    }

    public static function getFromReplicadoByCodpes($codpes)
    {
        return app(ReplicadoGateway::class)->instructorByCodpes((string) $codpes);
    }
}
