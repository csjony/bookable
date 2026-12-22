<?php

declare(strict_types=1);

namespace App\Controller;

use App\Command\DemoResetCommand;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Serves the booking web app (public/app) and tells it whether this is the demo. */
final class HomeController extends AbstractController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public/app/index.html')]
        private readonly string $page,
        #[Autowire('%env(bool:APP_DEMO)%')]
        private readonly bool $demo,
    ) {
    }

    #[Route('/', methods: ['GET'])]
    public function home(): BinaryFileResponse
    {
        $response = new BinaryFileResponse($this->page);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'no-cache');

        return $response;
    }

    /** Public: the demo's sign-in buttons. Empty outside the demo. */
    #[Route('/config.json', methods: ['GET'])]
    public function config(): JsonResponse
    {
        return $this->json(['demo' => $this->demo ? [
            ['label' => 'Maya (team member)', 'token' => DemoResetCommand::MEMBER_TOKEN],
            ['label' => 'Office manager (admin)', 'token' => DemoResetCommand::ADMIN_TOKEN],
        ] : []]);
    }
}
