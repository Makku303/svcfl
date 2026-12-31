<?php

namespace Tests\Feature\Modules\Specimens;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SpecimenWorklistIndexSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_specimen_status_created_at_worklist_index_has_expected_name_and_column_order(): void
    {
        $indexes = collect(Schema::getIndexes('specimens'))->keyBy('name');

        $this->assertArrayHasKey('specimens_status_created_at_index', $indexes);
        $this->assertSame(
            ['status', 'created_at'],
            $indexes['specimens_status_created_at_index']['columns'],
        );
    }
}
