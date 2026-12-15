<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExaminationClinicalMetadataApproval>
 */
class ExaminationClinicalMetadataApprovalFactory extends Factory
{
    protected $model = ExaminationClinicalMetadataApproval::class;

    public function definition(): array
    {
        return [
            'examination_id' => Examination::factory(),
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('blood'),
            'source' => 'Test approval source',
            'approver_id' => User::factory(),
            'approver_role_label' => 'Laboratory Lead',
            'effective_from' => now()->startOfDay(),
            'effective_to' => null,
        ];
    }
}
