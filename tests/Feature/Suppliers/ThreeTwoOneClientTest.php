<?php

namespace Tests\Feature\Suppliers;

use App\Models\SupplierCall;
use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\NotConfirmedYet;
use App\Suppliers\Outcome;
use App\Suppliers\ThreeTwoOne\Client;
use App\Suppliers\ThreeTwoOne\ThreeTwoOneSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ThreeTwoOneClientTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.test/api/tmo/v1/*';

    private function supplier(int $queryRetries = 1): ThreeTwoOneSupplier
    {
        return new ThreeTwoOneSupplier(new Client([
            'base_url' => 'https://api.test',
            'client_id' => 'test-client',
            'api_key' => 'test-key-not-real',
            'timeout' => 5,
            'query_timeout' => 5,
            'query_retries' => $queryRetries,
        ]));
    }

    private function activation(?Address $e911 = null): ActivationRequest
    {
        return new ActivationRequest('8901260000000001234', '32225', 'PLAN10', '350000000000001', 'line-1', $e911);
    }

    public function test_activation_success_returns_neutral_data_and_sends_the_documented_request(): void
    {
        Http::fake([self::URL => Http::response(['transactionId' => 'x', 'data' => [
            'status' => 'ACTIVE', 'msisdn' => '9045550101', 'iccid' => '8901260000000001234', 'accountId' => 'A1',
            'result' => [['result' => '100', 'status' => 'SUCCESS']], 'error' => null,
        ]])]);

        $result = $this->supplier()->activate($this->activation());

        $this->assertSame(Outcome::Success, $result->outcome);
        $this->assertSame(['msisdn' => '9045550101', 'iccid' => '8901260000000001234', 'account_id' => 'A1', 'status' => 'ACTIVE'], $result->data);

        Http::assertSent(function (Request $request) use ($result) {
            return $request->url() === 'https://api.test/api/tmo/v1/ActivateSubscriber'
                && $request->method() === 'POST'
                && $request->header('client-id')[0] === 'test-client'
                && $request->header('client-api-key')[0] === 'test-key-not-real'
                && $request->header('transaction-id')[0] === $result->transactionId
                && $request['sim'] === '8901260000000001234'
                && $request['plan_soc'] === 'PLAN10'
                && ! isset($request['e911AddressStreet1']);
        });
    }

    public function test_activation_with_e911_uses_the_address_endpoint(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['status' => 'ACTIVE', 'msisdn' => '1', 'result' => [], 'error' => null]])]);

        $this->supplier()->activate($this->activation(new Address('1 Main St', null, 'Jacksonville', 'FL', '32225')));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/ActivateSubscriberWithAddress')
            && $r['e911AddressCity'] === 'Jacksonville');
    }

    public function test_http_200_with_error_object_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['status' => null, 'result' => [],
            'error' => ['message' => 'Invalid SIM', 'error' => 'BadRequest', 'code' => 'SIM-001', 'statusCode' => 400]]])]);

        $result = $this->supplier()->activate($this->activation());

        $this->assertSame(Outcome::Failed, $result->outcome);
        $this->assertSame('SIM-001', $result->errorCode);
        $this->assertSame('Invalid SIM', $result->errorMessage);
        $this->assertSame([], $result->data);
    }

    public function test_empty_error_object_is_not_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['status' => 'ACTIVE', 'msisdn' => '1', 'result' => [],
            'error' => ['message' => null, 'error' => null, 'code' => null, 'statusCode' => 0]]])]);

        $this->assertSame(Outcome::Success, $this->supplier()->activate($this->activation())->outcome);
    }

    public function test_warning_result_is_done_with_a_warning(): void
    {
        Http::fake([self::URL => Http::response(['status' => 'SUCCESS', 'remaining' => 21, 'adjustment' => 10,
            'result' => [['result' => '100', 'status' => 'SUCCESS'], ['result' => 'GENS-0420', 'status' => 'WARNING']],
            'error' => null])]);

        $result = $this->supplier()->adjustBalance('9045550101', '8901260000000001234', 'data_mb', 10);

        $this->assertSame(Outcome::Warning, $result->outcome);
        $this->assertTrue($result->ok());
        $this->assertSame(['GENS-0420'], $result->warnings);
        $this->assertSame(['remaining' => 21, 'adjustment' => 10], $result->data);
        Http::assertSent(fn (Request $r) => $r['uom'] === 'MBYTES' && $r['bucketForDataTopUp'] === 'A');
    }

    public function test_error_result_row_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['result' => [['result' => 'GENS-0001', 'status' => 'ERROR']], 'error' => null]])]);

        $result = $this->supplier()->activate($this->activation());

        $this->assertSame(Outcome::Failed, $result->outcome);
        $this->assertSame('GENS-0001', $result->errorCode);
    }

    public function test_gateway_error_on_a_change_is_unknown_and_sent_only_once(): void
    {
        Http::fake([self::URL => Http::response('Bad gateway', 502)]);

        $result = $this->supplier(queryRetries: 3)->activate($this->activation());

        $this->assertSame(Outcome::Unknown, $result->outcome);
        Http::assertSentCount(1);
    }

    public function test_timeout_on_a_change_is_unknown_and_sent_only_once(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timed out');
        });

        $result = $this->supplier(queryRetries: 3)->activate($this->activation());

        $this->assertSame(Outcome::Unknown, $result->outcome);
        $this->assertSame('NO_ANSWER', $result->errorCode);
        $this->assertSame(1, $attempts);
        $this->assertSame('unknown', SupplierCall::first()->outcome);
    }

    public function test_client_error_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Unauthorized'], 401)]);

        $result = $this->supplier()->activate($this->activation());

        $this->assertSame(Outcome::Failed, $result->outcome);
        $this->assertSame('HTTP_401', $result->errorCode);
    }

    public function test_every_call_is_logged_masked_and_without_the_key(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['status' => 'ACTIVE', 'msisdn' => '9045550101',
            'iccid' => '8901260000000001234', 'result' => [], 'error' => null]])]);

        $result = $this->supplier()->activate($this->activation(new Address('1 Main St', null, 'Jacksonville', 'FL', '32225')));

        $call = SupplierCall::sole();
        $this->assertSame('321', $call->supplier);
        $this->assertSame('ActivateSubscriberWithAddress', $call->operation);
        $this->assertSame($result->transactionId, $call->transaction_id);
        $this->assertTrue($call->state_changing);
        $this->assertSame('***************1234', $call->request['sim']);
        $this->assertSame('***', $call->request['e911AddressStreet1']);
        $this->assertSame('******0101', $call->response['data']['msisdn']);
        $this->assertStringNotContainsString('test-key-not-real', json_encode($call->toArray()));
    }

    public function test_each_request_gets_its_own_transaction_id(): void
    {
        Http::fake([self::URL => Http::response(['data' => ['result' => [], 'error' => null]])]);

        $a = $this->supplier()->activate($this->activation());
        $b = $this->supplier()->activate($this->activation());

        $this->assertNotSame($a->transactionId, $b->transactionId);
    }

    public function test_queries_are_retried_with_a_new_transaction_id(): void
    {
        $ids = [];
        Http::fake(function (Request $request) use (&$ids) {
            $ids[] = $request->header('transaction-id')[0];

            return count($ids) === 1 ? Http::response('busy', 503) : Http::response(['data' => ['result' => [], 'error' => null]]);
        });

        $result = (new Client(['base_url' => 'https://api.test', 'client_id' => 'c', 'api_key' => 'k', 'query_retries' => 2]))
            ->query('QuerySIM', ['iccid' => '8901260000000001234']);

        $this->assertSame(Outcome::Success, $result->outcome);
        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertSame(2, SupplierCall::count());
    }

    public function test_unconfirmed_operations_refuse_to_send_a_guessed_request(): void
    {
        Http::fake();

        $this->expectException(NotConfirmedYet::class);
        try {
            $this->supplier()->suspend('9045550101');
        } finally {
            Http::assertNothingSent();
        }
    }
}
