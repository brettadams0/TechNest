<?php

declare(strict_types=1);

namespace TechNest\Controller;

use TechNest\Checkout\LastUnitRace;
use TechNest\Http\HttpException;
use TechNest\Http\Request;
use TechNest\Http\Response;
use TechNest\Security\Session;
use TechNest\Support\Clock;
use TechNest\View\View;

final class LastUnitController
{
    private const RACES = 'last_unit_races';

    public function __construct(
        private readonly LastUnitRace $race,
        private readonly Session $session,
        private readonly View $view,
        private readonly Clock $clock,
    ) {}

    public function create(Request $request): Response
    {
        $now = $this->clock->now()->getTimestamp();
        $races = array_filter($this->races(), static fn(int $created): bool => $created > $now - LastUnitRace::TTL);
        $recent = array_filter($races, static fn(int $created): bool => $created > $now - 60);
        if (count($recent) >= 10) {
            throw new HttpException(429, 'You can restock ten times per minute. Wait a minute and try again.');
        }

        $id = $this->race->create($now, $request->ip());
        $races[$id] = $now;
        $this->session->set(self::RACES, $races);
        $this->session->close();

        if ($request->input('mode') !== 'both') {
            return Response::json(['id' => $id, 'stock' => LastUnitRace::STARTING_STOCK], 201);
        }

        $results = [$this->race->buy($id, $now, 'a'), $this->race->buy($id, $now, 'b')];

        return Response::html($this->view->render('shop/last-unit-result', ['results' => $results]));
    }

    public function buy(Request $request, string $id, string $buyer): Response
    {
        $created = $this->races()[$id] ?? null;
        if ($created === null) {
            throw HttpException::notFound();
        }
        $this->session->close();

        return Response::json($this->race->buy($id, $created, $buyer));
    }

    /** @return array<string, int> */
    private function races(): array
    {
        $races = $this->session->get(self::RACES, []);
        if (!is_array($races)) {
            return [];
        }

        $valid = [];
        foreach ($races as $id => $created) {
            if (is_string($id) && is_int($created)) {
                $valid[$id] = $created;
            }
        }

        return $valid;
    }
}
