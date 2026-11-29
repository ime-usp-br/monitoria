<?php

namespace App\Models;

use App\Services\Replicado\ReplicadoGateway;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\SchoolClass;

class ClassSchedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'diasmnocp',
        'horent',
        'horsai',
    ];

    public function schoolclasses()
    {
        return $this->belongsToMany(SchoolClass::class);
    }

    public static function getFromReplicadoBySchoolClass($schoolclass){
        return app(ReplicadoGateway::class)->classSchedulesBySchoolClass($schoolclass);
    }
}
