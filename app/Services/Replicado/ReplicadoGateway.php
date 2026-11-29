<?php

namespace App\Services\Replicado;

use App\Models\Department;
use App\Models\Instructor;
use App\Models\SchoolTerm;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;

/**
 * Repositório/gateway de leitura do Replicado consumido pelos models.
 *
 * Toda a SQL do Replicado vive aqui (DTC-001). Os models delegam e deixam de
 * carregar SQL, preservando a API pública existente. Indisponibilidade é
 * propagada como ReplicadoUnavailableException por `ReplicadoService::rows()`
 * e nunca convertida em lista vazia (INV-011/CTN-034).
 */
class ReplicadoGateway
{
    private function service(): ReplicadoService
    {
        return app(ReplicadoService::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function studentByCodpes(string $codpes): array
    {
        $query = ' SELECT P.codpes, P.nompes AS nompes, P.nompesttd AS nome_social, EP.codema';
        $query .= ' FROM PESSOA AS P, EMAILPESSOA as EP';
        $query .= ' WHERE P.codpes = :codpes';
        $query .= ' AND EP.codpes = :codpes';
        $query .= ' AND EP.stamtr = :stamtr';
        $param = [
            'codpes' => $codpes,
            'stamtr' => 'S',
        ];

        $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

        if (! $res) {
            $query = ' SELECT P.codpes, P.nompes AS nompes, P.nompesttd AS nome_social, EP.codema';
            $query .= ' FROM PESSOA AS P, EMAILPESSOA as EP';
            $query .= ' WHERE P.codpes = :codpes';
            $query .= ' AND EP.codpes = :codpes';
            $param = [
                'codpes' => $codpes,
            ];

            $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);
        }

        return $res ? $res[0] : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function studentByNompes(string $nompes): array
    {
        $query = ' SELECT P.codpes, P.nompes AS nompes, P.nompesttd AS nome_social, EP.codema';
        $query .= ' FROM PESSOA AS P, EMAILPESSOA as EP';
        $query .= ' WHERE P.nompesttd LIKE :nompes';
        $query .= ' AND EP.codpes = P.codpes';
        $query .= ' AND EP.stamtr = :stamtr';
        $param = [
            'nompes' => '%'.$nompes.'%',
            'stamtr' => 'S',
        ];

        $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

        foreach ($res as $key => $pessoa) {
            if (! in_array('Aluno', User::getVinculosFromReplicadoByCodpes($pessoa['codpes']))) {
                unset($res[$key]);
            }
        }

        return array_values($res);
    }

    /**
     * Vínculo do aluno no período (dados importados do sistema antigo).
     */
    public function studentVinculoAtSchoolTerm(string $codpes, SchoolTerm $st): ?string
    {
        $query = ' SELECT VP.tipvin';
        $query .= ' FROM VINCULOPESSOAUSP AS VP';
        $query .= ' WHERE VP.codpes = :codpes';
        $query .= " AND VP.dtainivin <= convert(datetime, '".$st->started_at."', 103)";
        $query .= " AND (VP.dtafimvin IS NULL OR VP.dtafimvin >= convert(datetime, '".$st->started_at."', 103))";
        $param = [
            'codpes' => $codpes,
        ];

        $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

        $tipvin = array_column($res, 'tipvin');

        if (in_array('ALUNOPOS', $tipvin)) {
            return 'PósGraduação';
        }

        if (in_array('ALUNOGR', $tipvin)) {
            return 'Graduação';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $schoolclass
     * @return array<int, array<string, mixed>>
     */
    public function instructorsBySchoolClass(array $schoolclass): array
    {
        $query = ' SELECT M.codpes';
        $query .= ' FROM OCUPTURMA AS O, MINISTRANTE AS M';
        $query .= ' WHERE O.coddis = :coddis';
        $query .= ' AND O.codtur = :codtur';
        $query .= ' AND M.coddis = :coddis';
        $query .= ' AND M.codtur = :codtur';
        $query .= ' AND M.codperhor = O.codperhor';
        $param = [
            'coddis' => $schoolclass['coddis'],
            'codtur' => $schoolclass['codtur'],
        ];

        $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

        $instructors = [];
        foreach ($res as $codpes) {
            $instructors[] = $this->instructorByCodpes((string) $codpes['codpes']);
        }

        return $instructors;
    }

    /**
     * @return array<string, mixed>
     */
    public function instructorByCodpes(string $codpes): array
    {
        $query = ' SELECT P.codpes, P.nompes, P.nompesttd AS nome_social, VP.codset, EP.codema';
        $query .= ' FROM PESSOA AS P, VINCULOPESSOAUSP AS VP, EMAILPESSOA as EP';
        $query .= ' WHERE P.codpes = :codpes';
        $query .= ' AND VP.codpes = :codpes';
        $query .= ' AND VP.tipfnc = :tipfnc';
        $query .= ' AND EP.codpes = :codpes';
        $query .= ' AND (EP.stamtr = :stamtr)';
        $param = [
            'codpes' => $codpes,
            'tipfnc' => 'Docente',
            'stamtr' => 'S',
        ];

        $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

        if (! $res) {
            $query = ' SELECT P.codpes, P.nompes, P.nompesttd AS nome_social, VP.codset, EP.codema';
            $query .= ' FROM PESSOA AS P, VINCULOPESSOAUSP AS VP, EMAILPESSOA as EP';
            $query .= ' WHERE P.codpes = :codpes';
            $query .= ' AND VP.codpes = :codpes';
            $query .= ' AND VP.tipfnc = :tipfnc';
            $query .= ' AND EP.codpes = :codpes';
            $param = [
                'codpes' => $codpes,
                'tipfnc' => 'Docente',
            ];

            $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);
        }

        if (! $res) {
            return [];
        }

        $departmentData = $this->departmentByCodset((string) $res[0]['codset']);
        if (! $departmentData) {
            return [];
        }

        $res[0]['department_id'] = Department::updateOrCreate(
            ['codset' => $departmentData['codset']],
            $departmentData
        )->id;
        unset($res[0]['codset']);

        return $res[0];
    }

    /**
     * @param  array<string, mixed>  $schoolclass
     * @return array<int, array<string, mixed>>
     */
    public function classSchedulesBySchoolClass(array $schoolclass): array
    {
        $query = ' SELECT O.diasmnocp, P.horent, P.horsai';
        $query .= ' FROM OCUPTURMA AS O, PERIODOHORARIO AS P';
        $query .= ' WHERE O.coddis = :coddis';
        $query .= ' AND O.codtur = :codtur';
        $query .= ' AND P.codperhor = O.codperhor';
        $param = [
            'coddis' => $schoolclass['coddis'],
            'codtur' => $schoolclass['codtur'],
        ];

        return $this->service()->rows($query, $param);
    }

    /**
     * @return array<int, string>
     */
    public function disciplinesBySchoolTermAndInstructor(SchoolTerm $st, Instructor $instructor): array
    {
        $query = ' SELECT M.coddis';
        $query .= ' FROM MINISTRANTE AS M';
        $query .= ' WHERE M.codtur LIKE :codtur';
        $query .= ' AND M.codpes = :codpes';
        $param = [
            'codpes' => $instructor->codpes,
            'codtur' => $st->year.($st->period == '1° Semestre' ? '1' : '2').'%',
        ];

        return array_column(
            array_unique($this->service()->rows($query, $param), SORT_REGULAR),
            'coddis'
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function disciplinesByInstitute(string $sglund): array
    {
        $query = ' SELECT DC.coddis';
        $query .= ' FROM UNIDADE AS U, SETOR AS S, PREFIXODISCIP AS PD, DISCIPGRCODIGO AS DC';
        $query .= ' WHERE (U.sglund LIKE :sglund)';
        $query .= ' AND S.codund = U.codund';
        $query .= ' AND PD.codset = S.codset';
        $query .= ' AND DC.codclg = PD.codclg';
        $param = [
            'sglund' => $sglund,
        ];

        return array_unique($this->service()->rows($query, $param), SORT_REGULAR);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function schoolClassesBySchoolTerm(SchoolTerm $schoolTerm): array
    {
        $disciplinas = $this->disciplinesByInstitute((string) config('monitoria.unidade'));

        $periodo = [
            '1° Semestre' => '1',
            '2° Semestre' => '2',
        ];
        $schoolclasses = [];
        foreach ($disciplinas as $disc) {
            $codtur = $schoolTerm->year;
            $codtur .= $periodo[$schoolTerm->period].'%';
            $coddis = $disc['coddis'];

            $query = ' SELECT T.codtur, T.coddis, D.nomdis, T.dtainitur, T.dtafimtur, T.tiptur, DC.pfxdisval';
            $query .= ' FROM TURMAGR AS T, DISCIPLINAGR AS D, DISCIPGRCODIGO AS DC';
            $query .= ' WHERE (T.coddis = :coddis)';
            $query .= ' AND T.codtur LIKE :codtur';
            $query .= ' AND T.verdis = (SELECT MAX(T2.verdis) 
                                        FROM TURMAGR AS T2 
                                        WHERE T2.coddis = :coddis AND T2.codtur LIKE :codtur)';
            $query .= ' AND D.coddis = T.coddis';
            $query .= ' AND D.verdis = T.verdis';
            $query .= ' AND DC.coddis = T.coddis';
            $param = [
                'coddis' => $coddis,
                'codtur' => $codtur,
            ];

            $turmas = $this->service()->rows($query, $param);

            foreach ($turmas as $key => $turma) {
                $turmas[$key]['class_schedules'] = $this->classSchedulesBySchoolClass($turma);
                $turmas[$key]['instructors'] = $this->instructorsBySchoolClass($turma);
                $departmentData = $this->departmentByNomabvset($turma['pfxdisval']);
                $turmas[$key]['department_id'] = Department::updateOrCreate(
                    ['codset' => $departmentData['codset']],
                    $departmentData
                )->id;
                $turmas[$key]['school_term_id'] = $schoolTerm->id;
                $turmas[$key]['dtainitur'] = Carbon::createFromFormat('Y-m-d H:i:s', $turma['dtainitur'])->format('d/m/Y');
                $turmas[$key]['dtafimtur'] = Carbon::createFromFormat('Y-m-d H:i:s', $turma['dtafimtur'])->format('d/m/Y');
                unset($turmas[$key]['pfxdisval']);
            }
            $schoolclasses = array_merge($schoolclasses, $turmas);
        }

        return $schoolclasses;
    }

    public function estimatedEnrollment(string $coddis, string $codtur): ?int
    {
        $query = ' SELECT (T.numins+T.numinscpl+T.numinsopt+T.numinsecr+T.numinsoptlre) AS TOTALINSCRITOS';
        $query .= ' FROM TURMAGR AS T';
        $query .= ' WHERE (T.coddis = :coddis)';
        $query .= ' AND T.codtur LIKE :codtur';
        $query .= ' AND T.verdis = (SELECT MAX(T.verdis) 
                                    FROM TURMAGR AS T 
                                    WHERE T.coddis = :coddis)';
        $param = [
            'coddis' => $coddis,
            'codtur' => $codtur,
        ];

        $res = $this->service()->rows($query, $param);

        return $res ? (int) $res[0]['TOTALINSCRITOS'] : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function departmentsByInstitute(string $sglund): array
    {
        $query = ' SELECT S.codset, S.nomabvset, S.nomset, U.sglund, U.nomund';
        $query .= ' FROM SETOR AS S, UNIDADE AS U';
        $query .= ' WHERE U.sglund = :sglund';
        $query .= ' AND S.codund = U.codund';
        $query .= ' AND S.tipset = :tipset';
        $param = [
            'sglund' => $sglund,
            'tipset' => 'Departamento de Ensino',
        ];

        return $this->service()->rows($query, $param);
    }

    /**
     * @return array<string, mixed>
     */
    public function departmentByNomabvset(string $nomabvset): array
    {
        $query = ' SELECT S.codset, S.nomabvset, S.nomset, U.sglund, U.nomund';
        $query .= ' FROM SETOR AS S, UNIDADE AS U';
        $query .= ' WHERE S.nomabvset = :nomabvset';
        $query .= ' AND U.codund = S.codund';
        $param = [
            'nomabvset' => $nomabvset,
        ];

        $res = $this->service()->rows($query, $param);

        return $res ? $res[0] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function departmentByCodset(string $codset): array
    {
        $query = ' SELECT S.codset, S.nomabvset, S.nomset, U.sglund, U.nomund';
        $query .= ' FROM SETOR AS S, UNIDADE AS U';
        $query .= ' WHERE S.codset = :codset';
        $query .= ' AND U.codund = S.codund';
        $param = [
            'codset' => $codset,
        ];

        return $this->service()->rows($query, $param)[0] ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function courseFromReplicado(Student $student, SchoolTerm $st): ?array
    {
        $vinculo = $this->studentVinculoAtSchoolTerm((string) $student->codpes, $st);

        if ($vinculo == 'Graduação') {
            $query = ' SELECT CGR.nomcur, UND.nomund, UND.sglund';
            $query .= ' FROM PROGRAMAGR AS PGR, HABILPROGGR AS HGR, CURSOGR AS CGR, COLEGIADO AS CLG, UNIDADE AS UND';
            $query .= ' WHERE PGR.codpes = :codpes';
            $query .= ' AND HGR.codpes = :codpes';
            $query .= ' AND HGR.codpgm = PGR.codpgm';
            $query .= ' AND CGR.codcur = HGR.codcur';
            $query .= ' AND CLG.codclg = CGR.codclg';
            $query .= " AND (CLG.sglclg = 'CPG' OR CLG.sglclg = 'CG')";
            $query .= ' AND UND.codund = CLG.codundrsp';
            $query .= " AND PGR.dtaing = (SELECT MAX(PGR2.dtaing)
                                            FROM PROGRAMAGR AS PGR2 
                                            WHERE PGR2.codpes = :codpes AND DATEDIFF(dd, PGR2.dtaing, convert(datetime, '".$st->started_at."', 103))  > 0)";
            $param = [
                'codpes' => $student->codpes,
            ];

            $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

            return $res ? $res[0] : null;
        }

        if ($vinculo == 'PósGraduação') {
            $query = ' SELECT AGP.nivpgm, NC.nomcur, UND.nomund, UND.sglund';
            $query .= ' FROM AGPROGRAMA AGP, AREA AS A, NOMECURSO as NC, CURSO as C, COLEGIADO AS CLG, UNIDADE AS UND';
            $query .= ' WHERE AGP.codpes = :codpes';
            $query .= " AND AGP.dtaselpgm = (SELECT MAX(AGP2.dtaselpgm)
                                            FROM AGPROGRAMA AS AGP2 
                                            WHERE AGP2.codpes = :codpes AND AGP2.dtaselpgm <= convert(datetime, '".$st->started_at."', 103))";
            $query .= ' AND A.codare = AGP.codare';
            $query .= ' AND NC.codcur = A.codcur';
            $query .= ' AND C.codcur = A.codcur';
            $query .= ' AND CLG.codclg = C.codclg';
            $query .= " AND CLG.sglclg = 'CPG'";
            $query .= ' AND UND.codund = CLG.codundrsp';
            $param = [
                'codpes' => $student->codpes,
            ];

            $res = array_unique($this->service()->rows($query, $param), SORT_REGULAR);

            if (! $res) {
                return null;
            }

            $nomcur = $res[0]['nivpgm'] == 'ME' ? 'Mestrado em ' : ($res[0]['nivpgm'] == 'DO' ? 'Doutorado em ' : ($res[0]['nivpgm'] == 'DD' ? 'Doutorado Direto em ' : ''));
            $nomcur .= $res[0]['nomcur'];
            $res[0]['nomcur'] = $nomcur;
            unset($res[0]['nivpgm']);

            return $res[0];
        }

        return null;
    }
}
