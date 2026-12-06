<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Command;

use Jul6Art\CoreBundle\Event\DeploymentEvent;
use Jul6Art\CoreBundle\Util\Clock;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Tells the application it is being deployed (since 3.16): dispatches a {@see DeploymentEvent} to its listeners.
 *
 * ```shell
 * bin/console core:deployment started  [--revision=<sha>]   # before the maintenance page goes up
 * bin/console core:deployment finished [--revision=<sha>]   # once it is lifted
 * bin/console core:deployment failed   [--revision=<sha>]   # when the deployment stops on an error
 * ```
 *
 * **It never fails a deployment**: an unknown state, a listener that throws — it says so and exits 0. Each listener is
 * called on its own, in the dispatcher's order: one that fails is logged and the next is still called.
 */
#[AsCommand(name: 'core:deployment', description: 'Tells the application it is being deployed: started, finished or failed')]
final class DeploymentCommand extends Command
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('state', InputArgument::REQUIRED, 'started, finished or failed')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'The commit deployed (7 to 40 hexadecimal characters)');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $input->getArgument('state');
        if (!\is_string($state) || !\in_array($state, DeploymentEvent::STATES, true)) {
            $output->writeln(\sprintf('No deployment state "%s": started, finished or failed. Nothing was dispatched.', \is_string($state) ? $state : ''));

            return Command::SUCCESS;
        }
        $revision = $input->getOption('revision');
        $revision = \is_string($revision) && 1 === preg_match('/^[0-9a-f]{7,40}$/', $revision) ? $revision : null;

        $event = new DeploymentEvent($state, $revision, Clock::now());
        $heard = 0;
        $failed = 0;
        foreach ($this->dispatcher->getListeners(DeploymentEvent::NAME) as $listener) {
            if ($event->isPropagationStopped()) {
                break;
            }
            try {
                $listener($event, DeploymentEvent::NAME, $this->dispatcher);
                ++$heard;
            } catch (\Throwable $exception) {
                ++$failed;
                $this->logger?->error('A listener of the deployment failed: {message}', ['state' => $state, 'exception' => $exception, 'message' => $exception->getMessage()]);
                $output->writeln(\sprintf('A listener failed (%s): the others are still called, the deployment goes on.', $exception->getMessage()));
            }
        }

        $output->writeln(\sprintf('Deployment %s: %d listener(s) heard it%s.', $state, $heard, $failed > 0 ? \sprintf(', %d failed', $failed) : ''));

        return Command::SUCCESS;
    }
}
