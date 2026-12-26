<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/** Traduit les événements du pare-feu et du noyau en entrées du journal de sécurité. */
final class JournalSecuriteSubscriber implements EventSubscriberInterface
{
    // Avant l’écouteur du pare-feu (priorité 1), qui transforme les refus d’accès.
    private const PRIORITE_EXCEPTION = 2;

    /** Pages ouvertes aux anonymes où un refus ne peut venir que d’un jeton CSRF invalide. */
    private const ROUTES_ANONYMES_JOURNALISEES = [
        'app_sortie_consommation',
        'app_mot_de_passe_oublie',
        'app_reinitialiser_mot_de_passe',
    ];

    public function __construct(
        private readonly JournalSecurite $journal,
        private readonly Security $security,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'connexionReussie',
            LoginFailureEvent::class => 'connexionEchouee',
            LogoutEvent::class => 'deconnexion',
            KernelEvents::EXCEPTION => ['exception', self::PRIORITE_EXCEPTION],
        ];
    }

    public function connexionReussie(LoginSuccessEvent $event): void
    {
        $this->journal->connexionReussie($event->getUser());
    }

    public function connexionEchouee(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $badge = $event->getPassport()?->getBadge(UserBadge::class);
        $saisie = $request->request->all()['_username'] ?? '';
        $identifiant = $badge instanceof UserBadge ? $badge->getUserIdentifier() : (is_string($saisie) ? $saisie : '');

        if ($event->getException() instanceof TooManyLoginAttemptsAuthenticationException) {
            $this->journal->connexionLimitee($identifiant, $request->getClientIp());

            return;
        }

        $this->journal->connexionEchouee($identifiant, $request->getClientIp());
    }

    public function deconnexion(LogoutEvent $event): void
    {
        $utilisateur = $event->getToken()?->getUser();
        if (null !== $utilisateur) {
            $this->journal->deconnexion($utilisateur);
        }
    }

    public function exception(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $exception = $event->getThrowable();
        $request = $event->getRequest();

        if ($exception instanceof TooManyRequestsHttpException) {
            $this->journal->limitationDebit($this->route($request), $request->getMethod(), $request->getClientIp());

            return;
        }

        if (!$exception instanceof AccessDeniedException
            && !$exception instanceof AccessDeniedHttpException
            && !$exception instanceof LogoutException) {
            return;
        }

        $utilisateur = $this->security->getUser();
        // Un anonyme renvoyé vers la connexion n’est pas un événement à journaliser.
        if (null === $utilisateur && !in_array($this->route($request), self::ROUTES_ANONYMES_JOURNALISEES, true)) {
            return;
        }

        $this->journal->accesRefuse($utilisateur, $this->route($request), $request->getMethod());
    }

    private function route(Request $request): string
    {
        return $request->attributes->getString('_route');
    }
}
