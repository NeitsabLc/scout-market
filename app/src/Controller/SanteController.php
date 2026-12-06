<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as ExceptionDbal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SanteController extends AbstractController
{
    #[Route('/health', name: 'app_sante', methods: ['GET'])]
    public function __invoke(Connection $connexion): Response
    {
        try {
            $connexion->executeQuery('SELECT 1');
        } catch (ExceptionDbal) {
            return $this->reponse('indisponible', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->reponse('ok', Response::HTTP_OK);
    }

    private function reponse(string $etat, int $code): Response
    {
        return new Response($etat, $code, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
