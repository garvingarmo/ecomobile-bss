<?php

namespace Tests\Feature\Suppliers;

use App\Suppliers\ActivationRequest;
use App\Suppliers\Fake\FakeSupplier;
use App\Suppliers\Outcome;
use App\Suppliers\Suppliers;
use App\Suppliers\ThreeTwoOne\ThreeTwoOneSupplier;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class SuppliersTest extends TestCase
{
    public function test_fake_driver_by_default_and_never_calls_out(): void
    {
        Http::fake();
        config(['suppliers.321.driver' => 'fake']);

        $supplier = app(Suppliers::class)->get('321');
        $result = $supplier->activate(new ActivationRequest('8901260000000001234', '32225', 'PLAN10'));

        $this->assertInstanceOf(FakeSupplier::class, $supplier);
        $this->assertSame('321', $supplier->code());
        $this->assertTrue($result->ok());
        $this->assertMatchesRegularExpression('/^555\d{7}$/', $result->get('msisdn'));
        Http::assertNothingSent();
    }

    public function test_live_driver_gives_the_321_adapter(): void
    {
        config(['suppliers.321.driver' => 'live']);

        $this->assertInstanceOf(ThreeTwoOneSupplier::class, (new Suppliers)->get('321'));
    }

    public function test_unknown_supplier_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Suppliers)->get('nope');
    }

    public function test_fake_unhappy_paths(): void
    {
        $fake = new FakeSupplier;

        $this->assertSame(Outcome::Failed, $fake->activate(new ActivationRequest('8901260000000000000', '32225', 'P'))->outcome);
        $this->assertSame(Outcome::Unknown, $fake->activate(new ActivationRequest('8901260000000009999', '32225', 'P'))->outcome);
        $this->assertSame(Outcome::Warning, $fake->activate(new ActivationRequest('8901260000000001234', '32225', 'WARN'))->outcome);
    }
}
