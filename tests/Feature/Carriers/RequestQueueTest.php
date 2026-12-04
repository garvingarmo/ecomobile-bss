<?php

namespace Tests\Feature\Carriers;

use App\Carriers\CarrierUnavailable;
use App\Carriers\RequestQueue;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\CarrierRequest;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/** Uses the fake 321 adapter: ICCID ending 9999 = no answer, 0000 = refused. */
class RequestQueueTest extends TestCase
{
    use RefreshDatabase;

    private RequestQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        Carrier::where('code', '321')->update(['status' => 'live']);
        CarrierFunction::whereIn('function', ['sim_status', 'activate', 'suspend', 'restore'])->update(['enabled' => true]);
        $this->queue = app(RequestQueue::class);
    }

    private function activate(string $iccid, ?string $line = 'line:1', array $extra = []): CarrierRequest
    {
        return $this->queue->submit('321', 'activate', ['iccid' => $iccid, 'zip' => '32225', 'plan_code' => 'P10'], 'test', $line, ...$extra);
    }

    private function carrier(): Carrier
    {
        return Carrier::where('code', '321')->first();
    }

    public function test_a_request_is_stored_then_sent_and_done(): void
    {
        $r = $this->activate('8901260000000001236')->fresh();

        $this->assertSame('done', $r->status);
        $this->assertSame('success', $r->result['outcome']);
        $this->assertMatchesRegularExpression('/^555\d{7}$/', $r->result['data']['msisdn']);
        $this->assertSame(1, $r->attempts);
        $this->assertNotNull($this->carrier()->last_ok_at);
    }

    public function test_paused_carrier_stores_and_waits_then_sends_when_back(): void
    {
        Settings::set('carriers.activations_when_down', 'queue', 'test', 'queue activations');
        $this->carrier()->update(['status' => 'paused']);

        $r = $this->activate('8901260000000001236')->fresh();
        $this->assertSame('waiting', $r->status);
        $this->assertSame('carrier paused', $r->wait_reason);

        $this->queue->tick();
        $this->assertSame('waiting', $r->fresh()->status);

        $this->carrier()->update(['status' => 'live']);
        $this->queue->tick();
        $this->assertSame('done', $r->fresh()->status);
    }

    public function test_activation_can_ask_to_be_refused_when_the_carrier_cannot_take_it(): void
    {
        $this->carrier()->update(['status' => 'paused']);

        $this->expectException(CarrierUnavailable::class);
        $this->queue->submit('321', 'activate', ['iccid' => '8901260000000001236', 'zip' => '32225', 'plan_code' => 'P'], 'test', refuseIfUnavailable: true);
    }

    public function test_by_default_activations_and_port_ins_are_refused_while_the_carrier_is_down_other_requests_wait(): void
    {
        $this->carrier()->update(['status' => 'paused']);
        foreach (['activate' => ['iccid' => '8901260000000001236', 'zip' => '32225', 'plan_code' => 'P'], 'port_in' => ['msisdn' => '5550000009']] as $fn => $args) {
            CarrierFunction::where('function', $fn)->update(['enabled' => true]);
            try {
                $this->queue->submit('321', $fn, $args, 'test');
                $this->fail("{$fn} should be refused");
            } catch (CarrierUnavailable $e) {
                $this->assertStringContainsString('paused', $e->getMessage());
            }
        }
        $this->assertSame(0, CarrierRequest::count());

        $this->assertSame('waiting', $this->queue->submit('321', 'suspend', ['msisdn' => '5550000001'], 'test')->status);

        $this->carrier()->update(['status' => 'live']);
        $this->assertSame('done', $this->activate('8901260000000001237')->fresh()->status);   // live: sent as usual
    }

    public function test_only_switched_on_functions_and_known_carriers(): void
    {
        CarrierFunction::where('function', 'suspend')->update(['enabled' => false]);

        try {
            $this->queue->submit('321', 'suspend', ['msisdn' => '5550000001'], 'test');
            $this->fail('should refuse');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not switched on', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->queue->submit('nope', 'suspend', ['msisdn' => '1'], 'test');
    }

    public function test_a_change_without_answer_is_unclear_and_never_resent_automatically(): void
    {
        $r = $this->activate('8901260000000009999')->fresh();

        $this->assertSame('unclear', $r->status);
        $this->assertSame('NO_ANSWER', $r->result['error_code']);

        $this->queue->tick();
        $this->queue->tick();
        $this->assertSame('unclear', $r->fresh()->status);
        $this->assertSame(1, $r->fresh()->attempts);
    }

    public function test_staff_resolve_an_unclear_change(): void
    {
        $a = $this->activate('8901260000000009999', 'line:a')->fresh();
        $this->assertTrue($this->queue->markDone($a, 'Ana: checked at the carrier, line is active'));
        $this->assertSame('done', $a->fresh()->status);
        $this->assertStringContainsString('Ana', $a->fresh()->resolved_by);

        $b = $this->activate('8901260000000009999', 'line:b')->fresh();
        // The carrier did not do it: staff resend (the fake still gives no answer, so unclear again, tries = 2).
        $this->assertTrue($this->queue->resend($b, 'Ana: not active at the carrier'));
        $this->assertSame(2, $b->fresh()->attempts);
        $this->assertSame('unclear', $b->fresh()->status);

        $this->assertTrue($this->queue->cancel($b->fresh(), 'Ana: customer gave up'));
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertFalse($this->queue->cancel($b->fresh(), 'twice'));
    }

    public function test_requests_for_the_same_line_go_in_order(): void
    {
        $first = $this->activate('8901260000000009999', 'line:7')->fresh();   // unclear
        $second = $this->queue->submit('321', 'suspend', ['msisdn' => '5550000007'], 'test', 'line:7')->fresh();

        $this->assertSame('waiting', $second->status);
        $this->assertSame('earlier request for the same line', $second->wait_reason);

        // Another line is not held up.
        $this->assertSame('done', $this->queue->submit('321', 'suspend', ['msisdn' => '5550000008'], 'test', 'line:8')->fresh()->status);

        $this->queue->markDone($first, 'Ana: checked');
        $this->queue->tick();
        $this->assertSame('done', $second->fresh()->status);
    }

    public function test_a_lookup_without_answer_is_tried_again_later(): void
    {
        $r = $this->queue->submit('321', 'sim_status', ['iccid' => '8901260000000009999'], 'test')->fresh();

        $this->assertSame('waiting', $r->status);
        $this->assertSame('no answer, will retry', $r->wait_reason);
        $this->assertTrue($r->not_before->isFuture());
    }

    public function test_repeated_failures_mark_the_carrier_down_and_requests_wait(): void
    {
        Settings::set('carriers.activations_when_down', 'queue', 'test', 'queue activations');
        foreach (range(1, 5) as $i) {
            $this->activate('8901260000000009999', "line:x{$i}");
        }
        $this->assertSame('open', $this->carrier()->circuit);

        $waiting = $this->activate('8901260000000001236', 'line:y')->fresh();
        $this->assertSame('waiting', $waiting->status);
        $this->assertSame('carrier down', $waiting->wait_reason);

        // After the retry time the carrier is tried again; a good answer closes it.
        $this->travel(61)->seconds();
        $this->queue->tick();
        $this->assertSame('done', $waiting->fresh()->status);
        $this->assertSame('closed', $this->carrier()->circuit);
        $this->assertSame(0, $this->carrier()->failures_in_row);
    }

    public function test_a_refusal_is_final_and_does_not_count_as_down(): void
    {
        $r = $this->activate('8901260000000000000')->fresh();

        $this->assertSame('refused', $r->status);
        $this->assertSame('SIM_NOT_AVAILABLE', $r->result['error_code']);
        $this->assertSame('closed', $this->carrier()->circuit);
    }

    public function test_late_requests_expire_for_staff(): void
    {
        Settings::set('carriers.activations_when_down', 'queue', 'test', 'queue activations');
        $this->carrier()->update(['status' => 'paused']);
        $r = $this->activate('8901260000000001236', 'line:z', [null, now()->addMinutes(5)])->fresh();

        $this->travel(6)->minutes();
        $this->queue->tick();

        $this->assertSame('expired', $r->fresh()->status);
    }

    public function test_arguments_are_stored_encrypted_and_codes_never_in_the_result(): void
    {
        $r = $this->queue->submit('321', 'sim_status', ['iccid' => '8901260000000001236'], 'test')->fresh();

        $raw = (string) \DB::table('carrier_requests')->where('id', $r->id)->value('payload');
        $this->assertStringNotContainsString('8901260000000001236', $raw);
        $this->assertSame('8901260000000001236', $r->payload['iccid']);
        $this->assertArrayNotHasKey('puk1', $r->result['data']);
    }
}
