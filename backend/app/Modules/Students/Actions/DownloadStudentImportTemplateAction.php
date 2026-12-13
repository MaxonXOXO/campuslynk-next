<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

final class DownloadStudentImportTemplateAction
{
    public function execute(): string
    {
        $headers = [
            'admission_number',
            'name',
            'admission_type',
            'admission_year',
            'registration_number',
            'roll_number',
            'sbte_number',
            'email',
            'phone',
            'date_of_birth',
            'date_of_joining',
            'gender',
            'quota',
            'guardian_name',
            'guardian_relationship',
            'guardian_mobile',
        ];

        $sample = [
            '3966/26',
            'Aarav Krishnan',
            'Regular',
            '2026',
            '',
            '1',
            '',
            '',
            '9876543210',
            '2008-05-14',
            '2026-07-01',
            'Male',
            'GN',
            'Krishnan Nair',
            'Father',
            '9876543211',
        ];

        return implode(',', $headers)."\n".implode(',', $sample)."\n";
    }
}
