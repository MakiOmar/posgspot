<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Contact;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Modules\Repair\Entities\ExternalLocation;
use Modules\Repair\Entities\JobSheet;
use Modules\Repair\Entities\RepairStatus;
use Modules\Repair\Http\Controllers\DataController;
use Tests\TestCase;

/**
 * Staff/POS-only current device location on repair job sheets.
 */
class RepairJobSheetCurrentLocationTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(JobSheet::class) || ! Schema::hasTable('repair_job_sheets')) {
            $this->markTestSkipped('Repair job sheets table is not available.');
        }

        if (! Schema::hasColumn('repair_job_sheets', 'current_location_id')) {
            $this->markTestSkipped('current_location_id column is not migrated yet.');
        }
    }

    private function admin(): User
    {
        $user = User::where('business_id', self::BUSINESS_ID)
            ->where('allow_login', 1)
            ->whereNotNull('username')
            ->first();
        if (! $user) {
            $this->markTestSkipped('No login user for business 1.');
        }
        config(['constants.administrator_usernames' => $user->username]);

        return $user;
    }

    /**
     * @return array{0: BusinessLocation, 1: BusinessLocation|null, 2: Contact, 3: RepairStatus}
     */
    private function fixtures(): array
    {
        $locations = BusinessLocation::where('business_id', self::BUSINESS_ID)
            ->orderBy('id')
            ->take(2)
            ->get();
        if ($locations->isEmpty()) {
            $this->markTestSkipped('No business locations for business 1.');
        }

        $contact = Contact::where('business_id', self::BUSINESS_ID)
            ->where('type', 'customer')
            ->first();
        if (! $contact) {
            $this->markTestSkipped('No customer contact for business 1.');
        }

        $status = RepairStatus::where('business_id', self::BUSINESS_ID)->first();
        if (! $status) {
            $this->markTestSkipped('No repair status for business 1.');
        }

        return [$locations[0], $locations->get(1), $contact, $status];
    }

    public function test_job_sheet_tracks_current_location_separately_from_intake(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();
        $current = $secondLocation ?: $location;

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $current->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-LOC-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-LOC-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $this->assertSame((int) $location->id, (int) $jobSheet->location_id);
        $this->assertSame((int) $current->id, (int) $jobSheet->current_location_id);
        $this->assertSame((int) $current->id, $jobSheet->effectiveCurrentLocationId());

        $jobSheet->current_location_id = null;
        $this->assertSame((int) $location->id, $jobSheet->effectiveCurrentLocationId());
    }

    public function test_pos_after_sale_saved_does_not_move_device_location(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();
        if (! $secondLocation) {
            $this->markTestSkipped('Need two business locations to move a device.');
        }

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $location->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-LOC-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-LOC-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $existing = \App\Transaction::where('business_id', self::BUSINESS_ID)
            ->where('type', 'sell')
            ->orderByDesc('id')
            ->first();
        if (! $existing) {
            $this->markTestSkipped('No sell transaction to attach repair fields.');
        }

        $existing->repair_job_sheet_id = $jobSheet->id;
        $existing->repair_status_id = $status->id;

        $controller = new DataController();
        $controller->after_sale_saved([
            'transaction' => $existing,
            'input' => [
                'repair_job_sheet_id' => $jobSheet->id,
                'repair_status_id' => $status->id,
                'repair_current_location_id' => $secondLocation->id,
            ],
        ]);

        $jobSheet->refresh();
        // Location moves only via confirm-receive transfers — POS must not relocate the device.
        $this->assertSame((int) $location->id, (int) $jobSheet->current_location_id);
        $this->assertSame((int) $location->id, (int) $jobSheet->location_id);
    }

    public function test_storefront_lookup_does_not_expose_current_location(): void
    {
        [$location, $secondLocation, $contact, $status] = $this->fixtures();

        $jobSheet = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => ($secondLocation ?: $location)->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-WEB-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-WEB-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $this->admin()->id,
        ]);

        $response = $this->postJson('/api/storefront/v1/repair/status', [
            'search_type' => 'job_sheet_no',
            'search_number' => $jobSheet->job_sheet_no,
        ]);

        if (in_array($response->status(), [503, 404], true) && $response->json('success') === false) {
            // Module unavailable or not found path still must not leak location keys on success payloads.
            $this->assertArrayNotHasKey('current_location', $response->json('data') ?? []);
            $this->assertArrayNotHasKey('current_location_id', $response->json('data') ?? []);

            return;
        }

        $response->assertOk();
        $payload = $response->json('data');
        $this->assertIsArray($payload);
        $first = $payload[0] ?? $payload;
        $this->assertIsArray($first);
        $this->assertArrayNotHasKey('current_location', $first);
        $this->assertArrayNotHasKey('current_location_id', $first);
        $this->assertArrayNotHasKey('location_id', $first);
        $this->assertArrayNotHasKey('location', $first);
    }

    public function test_job_sheet_list_shows_current_location_filter(): void
    {
        $this->skipIfRepairListUnavailable();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/repair/job-sheet')
            ->assertOk()
            ->assertSee('id="current_place"', false)
            ->assertSee(__('repair::lang.device_current_location'), false)
            ->assertSee(__('repair::lang.received_at_location'), false);
    }

    public function test_job_sheet_list_filters_by_current_internal_location(): void
    {
        $this->skipIfRepairListUnavailable();
        [$location, $secondLocation, $contact, $status] = $this->fixtures();
        if (! $secondLocation) {
            $this->markTestSkipped('Need two business locations to move a device.');
        }

        $admin = $this->admin();
        $moved = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $secondLocation->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-CUR-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-CUR-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $admin->id,
        ]);
        $stayed = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $location->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-CUR-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-CUR-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $admin->id,
        ]);

        $atCurrent = $this->listedJobSheetNos($admin, [
            'current_place' => 'internal:'.$secondLocation->id,
            'search' => $moved->job_sheet_no,
        ]);
        $this->assertStringContainsString($moved->job_sheet_no, $atCurrent);
        $this->assertStringNotContainsString($stayed->job_sheet_no, $atCurrent);

        $atIntakeCurrent = $this->listedJobSheetNos($admin, [
            'current_place' => 'internal:'.$location->id,
            'search' => $moved->job_sheet_no,
        ]);
        $this->assertStringNotContainsString($moved->job_sheet_no, $atIntakeCurrent);

        $receivedAtIntake = $this->listedJobSheetNos($admin, [
            'location_id' => $location->id,
            'search' => $moved->job_sheet_no,
        ]);
        $this->assertStringContainsString($moved->job_sheet_no, $receivedAtIntake);
    }

    public function test_job_sheet_list_filters_by_current_external_location(): void
    {
        $this->skipIfRepairListUnavailable();
        if (! Schema::hasTable('repair_external_locations')
            || ! Schema::hasColumn('repair_job_sheets', 'current_external_location_id')) {
            $this->markTestSkipped('External location tracking is not migrated yet.');
        }

        [$location, , $contact, $status] = $this->fixtures();
        $admin = $this->admin();
        $external = ExternalLocation::create([
            'business_id' => self::BUSINESS_ID,
            'name' => 'Partner Workshop '.uniqid(),
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $atPartner = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => null,
            'current_external_location_id' => $external->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-EXT-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-EXT-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $admin->id,
        ]);
        $inHouse = JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $location->id,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-EXT-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-EXT-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $admin->id,
        ]);

        $listed = $this->listedJobSheetNos($admin, [
            'current_place' => 'external:'.$external->id,
            'search' => $atPartner->job_sheet_no,
        ]);
        $this->assertStringContainsString($atPartner->job_sheet_no, $listed);
        $this->assertStringNotContainsString($inHouse->job_sheet_no, $listed);

        $internalListed = $this->listedJobSheetNos($admin, [
            'current_place' => 'internal:'.$location->id,
            'search' => $atPartner->job_sheet_no,
        ]);
        $this->assertStringNotContainsString($atPartner->job_sheet_no, $internalListed);
    }

    private function skipIfRepairListUnavailable(): void
    {
        $moduleUtil = app(ModuleUtil::class);
        if ($moduleUtil->isSuperadminInstalled()) {
            $package = \Modules\Superadmin\Entities\Subscription::active_subscription(self::BUSINESS_ID);
            if (empty($package) || empty($package['package_details']['repair_module'])) {
                $this->markTestSkipped('repair_module is not in the active subscription.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function listedJobSheetNos(User $admin, array $filters): string
    {
        $query = array_merge([
            'all_statuses' => 1,
            'draw' => 1,
            'start' => 0,
            'length' => 100,
        ], $filters);

        if (! empty($filters['search'])) {
            $query['search'] = ['value' => $filters['search']];
        }

        $response = $this->actingAs($admin)
            ->getJson('/repair/job-sheet?'.http_build_query($query), [
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

        $response->assertOk();

        return collect($response->json('data'))->pluck('job_sheet_no')->implode(' ');
    }
}
