<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Contact;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Modules\Repair\Entities\DeviceTransfer;
use Modules\Repair\Entities\ExternalLocation;
use Modules\Repair\Entities\JobSheet;
use Modules\Repair\Entities\JobSheetComment;
use Modules\Repair\Entities\RepairStatus;
use Tests\TestCase;

/**
 * Device transfers (internal/external + confirm receive) and job-sheet comments.
 */
class RepairDeviceTransferTrackingTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(JobSheet::class) || ! Schema::hasTable('repair_job_sheets')) {
            $this->markTestSkipped('Repair job sheets table is not available.');
        }

        if (! Schema::hasTable('repair_device_transfers')
            || ! Schema::hasTable('repair_external_locations')
            || ! Schema::hasTable('repair_job_sheet_comments')) {
            $this->markTestSkipped('Device transfer / comments migrations are not applied yet.');
        }

        if (! Schema::hasColumn('repair_job_sheets', 'current_external_location_id')) {
            $this->markTestSkipped('current_external_location_id column is not migrated yet.');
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
     * @return array{0: BusinessLocation, 1: BusinessLocation|null, 2: Contact, 3: RepairStatus, 4: User}
     */
    private function fixtures(): array
    {
        $admin = $this->admin();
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

        return [$locations[0], $locations->get(1), $contact, $status, $admin];
    }

    private function makeJobSheet(BusinessLocation $location, Contact $contact, RepairStatus $status, User $admin): JobSheet
    {
        return JobSheet::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $location->id,
            'current_location_id' => $location->id,
            'current_external_location_id' => null,
            'contact_id' => $contact->id,
            'job_sheet_no' => 'JS-TR-'.uniqid(),
            'service_type' => 'carry_in',
            'serial_no' => 'SN-TR-'.uniqid(),
            'status_id' => $status->id,
            'created_by' => $admin->id,
        ]);
    }

    public function test_effective_current_place_supports_external(): void
    {
        [$location, , $contact, $status, $admin] = $this->fixtures();

        $external = ExternalLocation::create([
            'business_id' => self::BUSINESS_ID,
            'name' => 'Partner Workshop '.uniqid(),
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);
        $jobSheet->applyCurrentPlace(DeviceTransfer::TYPE_EXTERNAL, null, (int) $external->id);
        $jobSheet->save();
        $jobSheet->load('currentExternalLocation');

        $place = $jobSheet->effectiveCurrentPlace();
        $this->assertSame(DeviceTransfer::TYPE_EXTERNAL, $place['type']);
        $this->assertSame((int) $external->id, (int) $place['id']);
        $this->assertSame($external->name, $place['name']);
        $this->assertNull($jobSheet->effectiveCurrentLocationId());
    }

    public function test_internal_transfer_updates_location_only_after_receive(): void
    {
        [$location, $secondLocation, $contact, $status, $admin] = $this->fixtures();
        if (! $secondLocation) {
            $this->markTestSkipped('Need two business locations for internal transfer.');
        }

        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);

        $this->actingAs($admin)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers', [
                'to_type' => 'internal',
                'to_location_id' => $secondLocation->id,
                'send_note' => 'Sending to branch',
            ])
            ->assertRedirect();

        $jobSheet->refresh();
        $this->assertSame((int) $location->id, (int) $jobSheet->current_location_id);
        $this->assertNull($jobSheet->current_external_location_id);

        $transfer = DeviceTransfer::where('job_sheet_id', $jobSheet->id)->latest('id')->first();
        $this->assertNotNull($transfer);
        $this->assertSame(DeviceTransfer::STATUS_IN_TRANSIT, $transfer->status);

        $this->actingAs($admin)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers/'.$transfer->id.'/receive', [
                'receive_note' => 'Arrived',
            ])
            ->assertRedirect();

        $jobSheet->refresh();
        $transfer->refresh();
        $this->assertSame(DeviceTransfer::STATUS_RECEIVED, $transfer->status);
        $this->assertSame((int) $secondLocation->id, (int) $jobSheet->current_location_id);
        $this->assertNull($jobSheet->current_external_location_id);
        $this->assertSame((int) $location->id, (int) $jobSheet->location_id);
    }

    public function test_external_transfer_receive_records_confirmed_by_and_sets_external_place(): void
    {
        [$location, , $contact, $status, $admin] = $this->fixtures();

        $external = ExternalLocation::create([
            'business_id' => self::BUSINESS_ID,
            'name' => 'External Lab '.uniqid(),
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);

        $this->actingAs($admin)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers', [
                'to_type' => 'external',
                'to_external_location_id' => $external->id,
                'send_note' => 'Out for specialized repair',
            ])
            ->assertRedirect();

        $transfer = DeviceTransfer::where('job_sheet_id', $jobSheet->id)->latest('id')->first();
        $this->assertNotNull($transfer);

        $this->actingAs($admin)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers/'.$transfer->id.'/receive', [
                'receive_note' => 'Partner confirmed',
                'external_confirmed_by' => 'Ahmed at lab',
            ])
            ->assertRedirect();

        $jobSheet->refresh();
        $transfer->refresh();
        $this->assertSame(DeviceTransfer::STATUS_RECEIVED, $transfer->status);
        $this->assertSame('Ahmed at lab', $transfer->external_confirmed_by);
        $this->assertNull($jobSheet->current_location_id);
        $this->assertSame((int) $external->id, (int) $jobSheet->current_external_location_id);
    }

    public function test_cannot_start_second_open_transfer(): void
    {
        [$location, $secondLocation, $contact, $status, $admin] = $this->fixtures();
        if (! $secondLocation) {
            $this->markTestSkipped('Need two business locations.');
        }

        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);

        $this->actingAs($admin)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers', [
                'to_type' => 'internal',
                'to_location_id' => $secondLocation->id,
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->from('/repair/job-sheet/'.$jobSheet->id)
            ->post('/repair/job-sheet/'.$jobSheet->id.'/transfers', [
                'to_type' => 'internal',
                'to_location_id' => $location->id,
            ]);

        $this->assertSame(
            1,
            DeviceTransfer::where('job_sheet_id', $jobSheet->id)->inTransit()->count()
        );
    }

    public function test_job_sheet_comments_store_author_and_timestamp(): void
    {
        [$location, , $contact, $status, $admin] = $this->fixtures();
        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);

        $response = $this->actingAs($admin)
            ->postJson('/repair/job-sheet/'.$jobSheet->id.'/comments', [
                'body' => 'Checked board — needs part',
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $comment = JobSheetComment::where('job_sheet_id', $jobSheet->id)->first();
        $this->assertNotNull($comment);
        $this->assertSame('Checked board — needs part', $comment->body);
        $this->assertSame((int) $admin->id, (int) $comment->created_by);
        $this->assertNotNull($comment->created_at);
    }

    public function test_storefront_does_not_expose_transfer_or_comment_fields(): void
    {
        [$location, , $contact, $status, $admin] = $this->fixtures();

        $external = ExternalLocation::create([
            'business_id' => self::BUSINESS_ID,
            'name' => 'Hidden External '.uniqid(),
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $jobSheet = $this->makeJobSheet($location, $contact, $status, $admin);
        $jobSheet->applyCurrentPlace(DeviceTransfer::TYPE_EXTERNAL, null, (int) $external->id);
        $jobSheet->save();

        JobSheetComment::create([
            'business_id' => self::BUSINESS_ID,
            'job_sheet_id' => $jobSheet->id,
            'body' => 'Staff only note',
            'created_by' => $admin->id,
        ]);

        $response = $this->postJson('/api/storefront/v1/repair/status', [
            'search_type' => 'job_sheet_no',
            'search_number' => $jobSheet->job_sheet_no,
        ]);

        $data = $response->json('data') ?? [];
        $first = is_array($data) ? ($data[0] ?? $data) : [];
        if (! is_array($first)) {
            $first = [];
        }

        foreach ([
            'current_location',
            'current_location_id',
            'current_external_location_id',
            'location_id',
            'transfers',
            'comments',
            'external_location',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $first);
        }
    }
}
