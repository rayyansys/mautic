<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\DashboardBundle\DashboardEvents;
use Mautic\DashboardBundle\Event\WidgetDetailEvent;
use Mautic\FormBundle\Controller\ResultController;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Rayyan: keeps contact data from users who may not view contacts, in the
 * places that only check the permission on the surrounding item: form
 * results (submissions) and the dashboard widgets that list contacts.
 */
final class ContactDataGuardSubscriber implements EventSubscriberInterface
{
    /**
     * Widgets that name individual contacts.
     */
    public const CONTACT_WIDGETS = [
        'sent.email.to.contacts',
        'upcoming.emails',
        'top.submitters',
    ];

    public function __construct(
        private readonly CorePermissions $security,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER                         => ['onController', 0],
            // Before the bundles' own subscribers, which run at priority 0.
            DashboardEvents::DASHBOARD_ON_MODULE_DETAIL_GENERATE => ['onWidgetDetailGenerate', 100],
        ];
    }

    /**
     * Viewing other users' contacts, as the contacts tabs require. Saving
     * segment or field permissions gives "view own" automatically, which
     * covers only the contacts a user owns.
     */
    public function canViewContacts(): bool
    {
        return $this->security->isAdmin() || $this->security->isGranted('lead:leads:viewother');
    }

    public function onController(ControllerEvent $event): void
    {
        $controller = $event->getController();
        $controller = is_array($controller) ? $controller[0] : $controller;

        if ($controller instanceof ResultController && !$this->canViewContacts()) {
            throw new AccessDeniedHttpException('Form results need permission to view contacts.');
        }
    }

    public function onWidgetDetailGenerate(WidgetDetailEvent $event): void
    {
        if (in_array($event->getType(), self::CONTACT_WIDGETS, true) && !$this->canViewContacts()) {
            $event->setErrorMessage($this->translator->trans('mautic.dashboard.missing.permission', ['%section%' => 'lead']));
            $event->stopPropagation();
        }
    }
}
