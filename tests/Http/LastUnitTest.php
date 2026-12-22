<?php

declare(strict_types=1);

namespace TechNest\Tests\Http;

use TechNest\Application;
use TechNest\Checkout\LastUnitRace;
use TechNest\Config;
use TechNest\Http\HttpException;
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

    /** public/index.php starts these requests without the store database. */
    public function testDemoRunsWithoutTheStoreDatabase(): void
    {
        $this->configure(['LAST_UNIT_DEMO' => '1'], withDatabase: false);
        $this->assertStatus(419, $this->post('/last-unit', withCsrfToken: false));
        $this->assertStatus(404, $this->post('/last-unit/' . str_repeat('a', 32) . '/a'));

        $id = $this->createRace();
        $this->assertStatus(419, $this->post('/last-unit/' . $id . '/a', withCsrfToken: false));
        $this->assertStatus(404, $this->post('/last-unit/' . $id . '/c'));
        $won = $this->post('/last-unit/' . $id . '/a');
        $this->assertStatus(200, $won);
        self::assertStringContainsString('"order": 1', $won->body);
        $lost = $this->post('/last-unit/' . $id . '/b');
        $this->assertStatus(200, $lost);
        self::assertStringContainsString('"order": null', $lost->body);
        self::assertStringContainsString('"stock": 0', $lost->body);
        $this->assertSee('Order #1 placed.', $this->post('/last-unit', ['mode' => 'both']));

        $this->session = new ArraySession();
        $this->configure(['LAST_UNIT_DEMO' => '1'], withDatabase: false);
        $this->assertStatus(404, $this->post('/last-unit/' . $id . '/a'));

        foreach ([[], ['APP_ENV' => 'production', 'LAST_UNIT_DEMO' => '1'], ['APP_ENV' => 'prod', 'LAST_UNIT_DEMO' => '1']] as $settings) {
            $this->configure($settings, withDatabase: false);
            $this->assertStatus(404, $this->post('/last-unit'));
        }
    }

    public function testFailedSeedLeavesNoFileAndShowsNoDetail(): void
    {
        $root = $this->raceDirectory . '-root';
        mkdir($root . '/database/migrations/sqlite', 0700, true);
        file_put_contents($root . '/database/migrations/sqlite/001_broken.sql', 'CREATE TABLE half_built (id INTEGER); BROKEN;');

        try {
            $this->configure(['LAST_UNIT_DEMO' => '1', 'APP_DEBUG' => '1'], withDatabase: false, raceRoot: $root);
            $response = $this->post('/last-unit');
            $this->assertStatus(500, $response);
            $this->assertDontSee('syntax error', $response);
            self::assertSame([], glob($this->raceDirectory . '/*.sqlite*'));
        } finally {
            unlink($root . '/database/migrations/sqlite/001_broken.sql');
            rmdir($root . '/database/migrations/sqlite');
            rmdir($root . '/database/migrations');
            rmdir($root . '/database');
            rmdir($root);
        }
    }

    public function testRaceRejectsAnUnknownBuyer(): void
    {
        $race = new LastUnitRace(TestDatabase::root(), $this->clock, $this->raceDirectory);
        $now = $this->clock->now()->getTimestamp();
        $id = $race->create($now);

        $this->expectException(HttpException::class);
        $race->buy($id, $now, 'c');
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
    private function configure(array $settings, bool $withDatabase = true, ?string $raceRoot = null): void
    {
        $this->app = new Application(
            TestDatabase::root(),
            Config::fromArray($settings),
            $withDatabase ? $this->db : null,
            $this->session,
            $this->clock,
            new LastUnitRace($raceRoot ?? TestDatabase::root(), $this->clock, $this->raceDirectory),
        );
    }
}
