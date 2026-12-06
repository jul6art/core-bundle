<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Tests\Functional;

use Jul6Art\CoreBundle\Command\DeploymentCommand;
use Jul6Art\CoreBundle\Event\DeploymentEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The application hears its own deployment (`core:deployment`): each listener gets the event, one that fails is passed
 * over, and the command never fails the deployment that calls it.
 */
#[CoversClass(DeploymentCommand::class)]
#[CoversClass(DeploymentEvent::class)]
final class DeploymentCommandTest extends AbstractFunctionalTestCase
{
    private ContainerInterface $container;

    /** @var list<string> */
    private array $heard = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->container = $this->boot();
        $dispatcher = $this->container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(DeploymentEvent::NAME, function (DeploymentEvent $event): void {
            $this->heard[] = \sprintf('first %s %s %s', $event->getState(), $event->getRevision() ?? '-', $event->isOver() ? 'over' : 'running');
        }, 10);
        $dispatcher->addListener(DeploymentEvent::NAME, static function (): never {
            throw new \RuntimeException('the monitoring is away');
        }, 5);
        $dispatcher->addListener(DeploymentEvent::NAME, function (DeploymentEvent $event): void {
            $this->heard[] = \sprintf('last %s', $event->isFailed() ? 'failed' : $event->getState());
        }, 0);
    }

    public function testEachListenerHearsTheDeploymentAndOneThatFailsStopsNothing(): void
    {
        $tester = $this->deployment(['state' => 'started', '--revision' => 'f00dfeed']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['first started f00dfeed running', 'last started'], $this->heard);
        self::assertStringContainsString('A listener failed (the monitoring is away)', $tester->getDisplay());
        self::assertStringContainsString('Deployment started: 2 listener(s) heard it, 1 failed.', $tester->getDisplay());

        $this->deployment(['state' => 'failed']);
        self::assertSame(['first started f00dfeed running', 'last started', 'first failed - over', 'last failed'], $this->heard);
    }

    public function testWhatItCannotReadNeverFailsTheDeployment(): void
    {
        $tester = $this->deployment(['state' => 'paused']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('No deployment state "paused"', $tester->getDisplay());
        self::assertSame([], $this->heard, 'nothing was dispatched');

        $this->deployment(['state' => 'finished', '--revision' => 'not a commit; rm -rf /']);
        self::assertSame(['first finished - over', 'last finished'], $this->heard, 'a revision that is not a commit is left out');
    }

    /**
     * @param array<string, string> $input
     */
    private function deployment(array $input): CommandTester
    {
        $command = $this->container->get(DeploymentCommand::class);
        self::assertInstanceOf(DeploymentCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }
}
