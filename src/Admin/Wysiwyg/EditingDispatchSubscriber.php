<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

use App\EventSubscriber\FindByPidRouterSubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lets `/programmes/{pid}` resolve inside an editing render.
 *
 * ===================== THE PROBLEM ======================================
 *
 * `/programmes/{pid}` is one route serving six page types. Its `_controller`
 * is the sentinel `!find_by_pid`, and App\EventSubscriber
 * \FindByPidRouterSubscriber looks the pid up and replaces the sentinel with
 * the right controller - but it begins
 *
 *     if (!$event->isMasterRequest()) { return; }
 *
 * and App\Admin\Wysiwyg\PageRenderer renders the page as a SUB-request. So
 * every programme page answered 500 with "Controller not found: service
 * "!find_by_pid" does not exist", which is the structural-identity check
 * earning its keep for the second time.
 *
 * ===================== WHY THIS, AND NOT DELETING THAT GUARD ============
 *
 * Three options. Deleting the guard changes the behaviour of a public
 * subscriber for every sub-request in the application, and there is a test
 * asserting it - the guard is somebody's deliberate decision and not mine to
 * reverse. Reimplementing the lookup here would be a second copy of a
 * six-way dispatch, which is the kind of duplication that is wrong six months
 * later. So this subscriber CALLS the existing one, handing it an event that
 * says master request, and does so only when
 *
 *   * this is a sub-request, AND
 *   * App\Admin\Wysiwyg\EditingContext says an editing render is in progress,
 *     which only PageRenderer can switch on and only from behind the admin
 *     firewall, AND
 *   * the controller is still the unresolved sentinel.
 *
 * There is no copy of the dispatch logic, and no public request behaves
 * differently than it did.
 */
class EditingDispatchSubscriber implements EventSubscriberInterface
{
    /** @var EditingContext */
    private $editing;

    /** @var FindByPidRouterSubscriber */
    private $findByPid;

    public function __construct(EditingContext $editing, FindByPidRouterSubscriber $findByPid)
    {
        $this->editing = $editing;
        $this->findByPid = $findByPid;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // AFTER FindByPidRouterSubscriber, which runs at 0 and declines.
            KernelEvents::REQUEST => [['resolveFindByPid', -1]],
        ];
    }

    public function resolveFindByPid(GetResponseEvent $event): void
    {
        if ($event->isMasterRequest() || !$this->editing->isEditing()) {
            return;
        }

        $request = $event->getRequest();
        if ($request->attributes->get('_controller') !== '!find_by_pid') {
            return;
        }

        $this->findByPid->updateController(new GetResponseEvent(
            $event->getKernel(),
            $request,
            HttpKernelInterface::MASTER_REQUEST
        ));
    }
}
