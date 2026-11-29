<?php

namespace App\Models;

use App\Services\Replicado\ReplicadoGateway;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Instructor;
use App\Models\SchoolClass;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'codset',
        'nomabvset',
        'nomset',
        'sglund',
        'nomund',
    ];

    public function instructors(){
        return $this->hasMany(Instructor::class);
    }

    public function schoolclasses(){
        return $this->hasMany(SchoolClass::class);
    }

    public static function getFromReplicadoByInstitute($sglund){
        return app(ReplicadoGateway::class)->departmentsByInstitute((string) $sglund);
    }

    public static function getFromReplicadoByNomabvset($nomabvset){
        return app(ReplicadoGateway::class)->departmentByNomabvset((string) $nomabvset);
    }

    public static function getFromReplicadoByCodset($codset){
        return app(ReplicadoGateway::class)->departmentByCodset((string) $codset);
    }
}
