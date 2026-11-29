<?php

namespace App\Models;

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

    public function getSexo()
    {
        try {
            $query = " SELECT P.sexpes";
            $query .= " FROM PESSOA AS P";
            $query .= " WHERE P.codpes = :codpes";
            $param = [
                'codpes' => $this->codpes,
            ];

            $res = app(\App\Services\Replicado\ReplicadoService::class)->rows($query, $param);
        } catch (\Throwable $e) {
            report($e);
            return null;
        }

        return !empty($res) ? $res[0]['sexpes'] : null;
    }

    public function getPronounTreatment()
    {
        $sexo = $this->getSexo();

        if($sexo == 'F'){
            return 'Profa. Dra. ';
        }else{
            return 'Prof. Dr. ';
        }
    }

    public static function getFromReplicadoBySchoolClass($schoolclass)
    {
        $query = " SELECT M.codpes";
        $query .= " FROM OCUPTURMA AS O, MINISTRANTE AS M";
        $query .= " WHERE O.coddis = :coddis";
        $query .= " AND O.codtur = :codtur";
        $query .= " AND M.coddis = :coddis";
        $query .= " AND M.codtur = :codtur";
        $query .= " AND M.codperhor = O.codperhor";
        $param = [
            'coddis' => $schoolclass['coddis'],
            'codtur' => $schoolclass['codtur'],
        ];

        $res = array_unique(app(\App\Services\Replicado\ReplicadoService::class)->rows($query, $param),SORT_REGULAR);

        $instructors = [];
        foreach($res as $codpes){
            array_push($instructors, SELF::getFromReplicadoByCodpes($codpes['codpes']));
        }

        return $instructors;
    }
    
    public static function getFromReplicadoByCodpes($codpes)
    {
        $query = " SELECT P.codpes, P.nompes, P.nompesttd AS nome_social, VP.codset, EP.codema";
        $query .= " FROM PESSOA AS P, VINCULOPESSOAUSP AS VP, EMAILPESSOA as EP";
        $query .= " WHERE P.codpes = :codpes";
        $query .= " AND VP.codpes = :codpes";
        $query .= " AND VP.tipfnc = :tipfnc";
        $query .= " AND EP.codpes = :codpes";
        $query .= " AND (EP.stamtr = :stamtr)";
        $param = [
            'codpes' => $codpes,
            'tipfnc' => 'Docente',
            'stamtr' => 'S'
        ];

        $res = array_unique(app(\App\Services\Replicado\ReplicadoService::class)->rows($query, $param),SORT_REGULAR);

        if(!$res){
            $query = " SELECT P.codpes, P.nompes, P.nompesttd AS nome_social, VP.codset, EP.codema";
            $query .= " FROM PESSOA AS P, VINCULOPESSOAUSP AS VP, EMAILPESSOA as EP";
            $query .= " WHERE P.codpes = :codpes";
            $query .= " AND VP.codpes = :codpes";
            $query .= " AND VP.tipfnc = :tipfnc";
            $query .= " AND EP.codpes = :codpes";
            $param = [
                'codpes' => $codpes,
                'tipfnc' => 'Docente',
            ];

            $res = array_unique(app(\App\Services\Replicado\ReplicadoService::class)->rows($query, $param),SORT_REGULAR);
        }

        if($res){
            $departmentData = Department::getFromReplicadoByCodset($res[0]["codset"]);
            if (! $departmentData) {
                return [];
            }
            $res[0]["department_id"] = Department::updateOrCreate(
                ['codset' => $departmentData['codset']],
                $departmentData
            )->id;
            unset($res[0]["codset"]);
    
            return $res[0];
        }else{
            return [];
        }
    }
}
