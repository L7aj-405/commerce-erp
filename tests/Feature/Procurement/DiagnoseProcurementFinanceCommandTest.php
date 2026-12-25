<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\QuotationTestCase;

/** PUR-02 D-B7: the pur:diagnose command reads and reports only; it never writes. */
class DiagnoseProcurementFinanceCommandTest extends QuotationTestCase
{
    public function test_every_report_and_lookup_runs_without_writing(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $before = DB::table('audit_logs')->count();

        $this->artisan('pur:diagnose', ['--organization' => $organization->id])->assertExitCode(0);
        $this->artisan('pur:diagnose', ['--organization' => $organization->id, '--requirement' => 'APV-000001', '--sales-order' => 'SO-000007'])->assertExitCode(0);

        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    public function test_an_unknown_organization_is_refused(): void
    {
        $this->artisan('pur:diagnose', ['--organization' => 999999])->assertExitCode(2);
    }
}
