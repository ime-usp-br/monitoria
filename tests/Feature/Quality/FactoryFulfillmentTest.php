<?php

namespace Tests\Feature\Quality;

use App\Models\Activity;
use App\Models\ClassSchedule;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\Recommendation;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FactoryFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_todas_as_factories_preenchidas_criam_registros_validos(): void
    {
        $records = [
            Activity::factory()->create(),
            ClassSchedule::factory()->create(),
            Department::factory()->create(),
            SchoolTerm::factory()->create(),
            Student::factory()->create(),
            Instructor::factory()->create(),
            SchoolClass::factory()->create(),
            Enrollment::factory()->create(),
            Frequency::factory()->create(),
            Requisition::factory()->create(),
            Recommendation::factory()->create(),
            SchoolRecord::factory()->create(),
            Selection::factory()->create(),
        ];

        foreach ($records as $record) {
            $this->assertTrue($record->exists);
            $this->assertNotNull($record->getKey());
        }
    }
}
