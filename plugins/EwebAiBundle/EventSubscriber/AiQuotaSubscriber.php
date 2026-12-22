<?php

declare(strict_types=1);

namespace MauticPlugin\EwebAiBundle\EventSubscriber;

use Mautic\CoreBundle\Helper\UserHelper;
use MauticPlugin\EwebAiBundle\Service\AiCopilotService;
use MauticPlugin\EwebAiBundle\Service\AiQuota;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Garde des routes qui interrogent le fournisseur d'IA, avant le contrôleur :
 * budget du mois de l'espace, puis nombre de demandes de la personne dans
 * l'heure. Refus en 429, avec un message prêt à afficher et `Retry-After`.
 *
 * Les autres routes du Copilot (créations validées côté serveur, compteurs)
 * n'appellent pas le fournisseur : elles ne sont ni gardées ni comptées.
 */
final class AiQuotaSubscriber implements EventSubscriberInterface
{
    public const ROUTES = [
        'eweb_ai_generate',
        'eweb_ai_assist',
        'eweb_ai_segment_suggest',
        'eweb_ai_email_abtest',
    ];

    public function __construct(
        private readonly AiCopilotService $copilot,
        private readonly AiQuota $quota,
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onController', 0]];
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = (string) $event->getRequest()->attributes->get('_route');
        if (!in_array($route, self::ROUTES, true)) {
            return;
        }

        // Droit ou clé absents : le contrôleur répond lui-même (403 ou 503).
        if (!$this->copilot->isEnabled()) {
            return;
        }

        $utilisateur = $this->userHelper->getUser(true);
        $id          = (int) $utilisateur?->getId();
        if (null === $utilisateur || $id <= 0) {
            return;
        }

        if ($this->quota->budgetAtteint()) {
            $this->refuser(
                $event,
                'quota',
                $this->translator->trans('mautic.eweb.ai.limite.budget'),
                AiQuota::secondesAvantMoisProchain(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
            );

            return;
        }

        $limite = $this->quota->limiteParHeure();
        if ($this->quota->demandesDeLHeure($id) >= $limite) {
            $secondes = $limite > 0 ? $this->quota->secondesAvantProchaineDemande($id) : 3600;
            $this->refuser(
                $event,
                'limite',
                $this->translator->trans('mautic.eweb.ai.limite.heure', [
                    '%limite%'  => $limite,
                    '%minutes%' => (int) ceil($secondes / 60),
                ]),
                $secondes,
            );

            return;
        }

        $this->quota->enregistrerDemande($id, (string) $utilisateur->getName());
    }

    private function refuser(ControllerEvent $event, string $code, string $message, int $secondes): void
    {
        $reponse = new JsonResponse(['error' => $code, 'message' => $message], Response::HTTP_TOO_MANY_REQUESTS);
        $reponse->headers->set('Retry-After', (string) max(1, $secondes));

        $event->setController(static fn (): JsonResponse => $reponse);
    }
}
