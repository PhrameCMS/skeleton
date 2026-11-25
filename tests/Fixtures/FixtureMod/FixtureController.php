<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use Nyholm\Psr7\Response;
use PhrameCms\Admin\Http\AdminResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class FixtureController
{
    public function __construct(
        private FixtureNoteRepository $notes,
        private AdminResponder $responder,
    ) {}

    public function publicStatus(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode([
                'module' => FixtureModModule::NAME,
                'public' => true,
                'note_count' => $this->notes->count(),
            ], JSON_THROW_ON_ERROR),
        );
    }

    public function adminPage(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responder->renderPage(
            request: $request,
            template: '@fixture_mod/page.html.twig',
            pageTitle: 'Fixture Notes',
            context: [
                'notes' => $this->notes->listAll(),
            ],
        );
    }
}
