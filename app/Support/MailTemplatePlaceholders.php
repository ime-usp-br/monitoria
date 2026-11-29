<?php

namespace App\Support;

/**
 * Catálogo oficial de placeholders por finalidade de e-mail (DEC-13).
 */
class MailTemplatePlaceholders
{
    /**
     * @var array<string, array<int, string>>
     */
    private const CATALOG = [
        'NotifySelectStudent' => ['student', 'schoolclass', 'selection', 'loop'],
        'NotifyInstructorAboutSelectAssistant' => ['schoolclass', 'instructor', 'plural', 'selection', 'loop'],
        'NotifyInstructorAboutAttendanceRecord' => ['schoolclass', 'instructor', 'student', 'month', 'year', 'period', 'link', 'selection', 'loop'],
        'NotifyStudentAboutSelfEvaluation' => ['student', 'instructor', 'schoolclass', 'selection', 'link', 'loop'],
        'NotifyInstructorAboutEvaluation' => ['student', 'instructor', 'schoolclass', 'selection', 'link', 'loop'],
        'NotifyStudentAboutSelectionConfirmation' => ['student', 'schoolclass', 'selection', 'link', 'loop'],
        'NotifyCertificateRequest' => ['student', 'schoolclass', 'schoolterm', 'selection', 'loop'],
    ];

    /**
     * @return array<int, string>
     */
    public static function for(?string $mailClass): array
    {
        return self::CATALOG[$mailClass] ?? [];
    }

    public static function supports(?string $mailClass): bool
    {
        return isset(self::CATALOG[$mailClass]);
    }

    /**
     * @return array<int, string>
     */
    public static function rootsIn(string $template): array
    {
        preg_match_all('/\$\s*([A-Za-z_][A-Za-z0-9_]*)/', $template, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    /**
     * @return array<int, string>
     */
    public static function unknownRoots(string $template, ?string $mailClass): array
    {
        $allowed = self::for($mailClass);

        if ($allowed === []) {
            return self::rootsIn($template);
        }

        return array_values(array_diff(self::rootsIn($template), $allowed));
    }
}
