<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Event;

/**
 * Dispatched by {@see \Jul6Art\CoreBundle\Command\DeploymentCommand} (`core:deployment`): the application hears its own
 * deployment, as the tooling that deploys it announces it — server-config calls `started` before the maintenance page
 * goes up, `finished` once it is lifted, `failed` when the deployment stops on an error.
 *
 * Subscribe to {@see self::NAME} to do what a deployment asks: silence an alert that would only say the application is
 * being deployed, announce it to a monitoring tool, warm something up once it is over. A listener that fails is logged
 * and passed over: it never stops another listener, nor the deployment.
 */
final class DeploymentEvent extends AbstractEvent
{
    public const string NAME = 'core.deployment';

    public const string STARTED = 'started';
    public const string FINISHED = 'finished';
    public const string FAILED = 'failed';

    /** @var list<string> */
    public const array STATES = [self::STARTED, self::FINISHED, self::FAILED];

    public function __construct(
        private readonly string $state,
        private readonly ?string $revision,
        private readonly \DateTimeImmutable $at,
    ) {
        parent::__construct();
    }

    /** One of {@see self::STATES}. */
    public function getState(): string
    {
        return $this->state;
    }

    public function isStarted(): bool
    {
        return self::STARTED === $this->state;
    }

    /** Over, whatever its outcome: finished or failed. */
    public function isOver(): bool
    {
        return self::STARTED !== $this->state;
    }

    public function isFailed(): bool
    {
        return self::FAILED === $this->state;
    }

    /** The commit deployed, when the tooling named one. */
    public function getRevision(): ?string
    {
        return $this->revision;
    }

    public function getAt(): \DateTimeImmutable
    {
        return $this->at;
    }
}
