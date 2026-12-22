<?php

declare(strict_types=1);

namespace TechNest\Tests\Http;

use TechNest\Application;
use TechNest\Checkout\LastUnitRace;
use TechNest\Config;
use TechNest\Security\ArraySession;
use TechNest\Tests\Support\HttpTestCase;
use TechNest\Tests\Support\TestDatabase;

final class LastUnitTest extends HttpTestCase
{
    private string $raceDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->raceDirectory = sys_get_temp_dir() . '/technest-test-' . bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->raceDirectory)) {
            foreach (glob($this->raceDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->raceDirectory);
        }
        parent::tearDown();
    }

    public function testRoutesAreOffByDefaultAndInProduction(): void
    {
        $this->assertStatus(404, $this->post('/last-unit', withCsrfToken: false));
        $this->assertDontSee('One left. Two buyers.', $this->get('/'));
        $this->configure(['APP_ENV' => 'production', 'LAST_UNIT_DEMO' => '1']);
        $this->assertStatus(404, $this->post('/last-unit'));
        $this->assertStatus(404, $this->post('/last-unit/' . str_repeat('a', 32) . '/a'));
    }

    public function testRaceUsesCsrfAndIsBoundToTheCreatingSession(): void
    {
        $this->configure(['LAST_UNIT_DEMO' => '1']);
        $this->assertStatus(419, $this->post('/last-unit', withCsrfToken: false));
        $id = $this->createRace();
        $this->assertStatus(419, $this->post('/last-unit/' . $id . '/a', withCsrfToken: false));
        $this->session = new ArraySession();
        $this->configure(['LAST_UNIT_DEMO' => '1']);
        $this->assertStatus(404, $this->post('/last-unit/' . $id . '/a'));
    }

    public function testSequentialFallbackPlacesOneSyntheticOrder(): void
    {
        $this->configure(['LAST_UNIT_DEMO' => '1']);
        $product = $this->fixtures->product(['stock' => 4]);
        $before = $this->fixtures->count('orders');
        $response = $this->post('/last-unit', ['mode' => 'both']);
        $this->assertStatus(200, $response);
        $this->assertSee('Order #1 placed.', $response);
        $this->assertSee('Wireless mouse is sold out and was removed from your cart.', $response);
        $this->assertSee('Without JavaScript the two run one after another.', $response);
        self::assertSame($before, $this->fixtures->count('orders'));
        self::assertSame(4, $this->fixtures->stock($product->id));
    }

    public function testQuotaAndExpiry(): void
    {
        $this->configure(['LAST_UNIT_DEMO' => '1']);
        $id = $this->createRace();
        for ($i = 1; $i < 10; ++$i) {
            $this->assertStatus(201, $this->post('/last-unit'));
        }
        $this->assertStatus(429, $this->post('/last-unit'));
        $this->clock->advance('+60 seconds');
        $this->assertStatus(201, $this->post('/last-unit'));
        $this->clock->advance('+540 seconds');
        $this->assertStatus(404, $this->post('/last-unit/' . $id . '/a'));
    }

    private function createRace(): string
    {
        $response = $this->post('/last-unit');
        $this->assertStatus(201, $response);
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsString($data['id'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $data['id']);

        return $data['id'];
    }

    /** @param array<string, string> $settings */
    private function configure(array $settings): void
    {
        $this->app = new Application(
            TestDatabase::root(),
            Config::fromArray($settings),
            $this->db,
            $this->session,
            $this->clock,
            new LastUnitRace(TestDatabase::root(), $this->clock, $this->raceDirectory),
        );
    }
}
