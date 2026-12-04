<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Jul6Art\CoreBundle\Attribute\Purgeable;
use Jul6Art\CoreBundle\Event\EntityPurgedEvent;
use Jul6Art\CoreBundle\Service\BulkPurgeGuard;
use Jul6Art\CoreBundle\Util\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Removes the rows whose retention policy has expired, as declared by {@see Purgeable}.
 *
 * ```shell
 * bin/console core:purge
 * bin/console core:purge --dry-run
 * bin/console core:purge --entity=AuditLog
 * bin/console core:purge --manager=apps_shop
 * ```
 *
 * The command is registered only when the ORM and a lock factory are both available — see
 * the bundle extension. It takes a lock before doing any work: two concurrent purges would
 * race on the same rows, and a prevented concurrent run exits `SUCCESS` so a scheduler does
 * not page anyone for a guard working as intended.
 *
 * Without `--manager`, it purges the entities of the default entity manager; with it, those of the one named — an
 * application mounted in another's kernel keeps its own (`apps_<name>`), and its schedule names it.
 *
 * It writes no audit trail of its own; it dispatches one {@see EntityPurgedEvent} per removed
 * row, after the flush, and lets the application record what it wants.
 */
#[AsCommand(
    name: 'core:purge',
    description: 'Purge expired entities based on #[Purgeable] retention policies.',
)]
final class PurgeCommand extends Command
{
    /** The entity manager of this run: the default one, or the one `--manager` names. */
    private EntityManagerInterface $manager;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly int $batchSize = 100,
        // Resolves an interval that names a parameter (`%app.retention%`). Optional so the
        // command still builds by hand; without it such an interval fails loudly below.
        private readonly ?ContainerBagInterface $parameters = null,
        // The entity managers `--manager` names. Optional for the same reason.
        private readonly ?ManagerRegistry $registry = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be purged without deleting')
            ->addOption('entity', null, InputOption::VALUE_REQUIRED, 'Purge only this entity (short class name, e.g. AuditLog)')
            ->addOption('manager', null, InputOption::VALUE_REQUIRED, 'Purge the entities of this entity manager instead of the default one');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $name = $input->getOption('manager');
        $name = \is_string($name) && '' !== $name ? $name : null;
        $manager = null === $name ? $this->entityManager : $this->namedManager($name);
        if (!$manager instanceof EntityManagerInterface) {
            $io->error(\sprintf('No entity manager "%s" to purge.', $name));

            return Command::INVALID;
        }
        $this->manager = $manager;

        // Daily purge: a 1h TTL sits comfortably above the worst case (a large tenant with
        // many expired rows and batched flushes) and well below the interval between runs.
        // One lock per entity manager: two purges race only on the same rows.
        $lock = $this->lockFactory->createLock(null === $name ? 'core:purge' : 'core:purge:'.$name, ttl: 3600);

        if (!$lock->acquire()) {
            $io->note('Another instance is already running, exiting.');

            return Command::SUCCESS;
        }

        try {
            return $this->purge($io, (bool) $input->getOption('dry-run'), $this->entityFilter($input));
        } finally {
            $lock->release();
        }
    }

    private function namedManager(string $name): ?EntityManagerInterface
    {
        if (!$this->registry instanceof ManagerRegistry || !\in_array($name, array_keys($this->registry->getManagerNames()), true)) {
            return null;
        }
        $manager = $this->registry->getManager($name);

        return $manager instanceof EntityManagerInterface ? $manager : null;
    }

    private function entityFilter(InputInterface $input): ?string
    {
        $filter = $input->getOption('entity');

        return \is_string($filter) && '' !== $filter ? $filter : null;
    }

    private function purge(SymfonyStyle $io, bool $dryRun, ?string $entityFilter): int
    {
        if ($dryRun) {
            $io->note('Dry-run mode — nothing will be deleted.');
        }

        $expressionLanguage = null;
        $total = 0;

        // ⚠️ Every bulk policy is checked BEFORE anything is deleted: a refused one stops the run with its reason,
        // rather than purging half the tables and failing on the next.
        try {
            foreach ($this->policies($entityFilter) as [$metadata, , $purgeable]) {
                if ($purgeable->bulk) {
                    BulkPurgeGuard::assertSafe($metadata, $purgeable);
                }
            }
        } catch (\LogicException $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        foreach ($this->manager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $reflection = new \ReflectionClass($metadata->getName());
            $attributes = $reflection->getAttributes(Purgeable::class);

            if ([] === $attributes) {
                continue;
            }

            $shortName = $reflection->getShortName();

            if (null !== $entityFilter && $shortName !== $entityFilter) {
                continue;
            }

            foreach ($attributes as $attribute) {
                $purgeable = $attribute->newInstance();

                // The expression engine is only built when a policy actually needs one, so
                // symfony/expression-language stays a suggestion rather than a requirement.
                if ('' !== $purgeable->condition) {
                    $expressionLanguage ??= new ExpressionLanguage();
                }

                $total += $purgeable->bulk
                    ? $this->purgeBulk($io, $metadata, $shortName, $purgeable, $dryRun)
                    : $this->purgeOne($io, $metadata->getName(), $shortName, $purgeable, $expressionLanguage, $dryRun);
            }
        }

        if (0 === $total) {
            $io->success('Nothing to purge.');

            return Command::SUCCESS;
        }

        $io->success(\sprintf('%d entities %s.', $total, $dryRun ? 'would be purged' : 'purged'));

        return Command::SUCCESS;
    }

    /**
     * ⚠️ The rows are read ONE BATCH AT A TIME, and this is the whole point of the method.
     *
     * A single `getResult()` hydrates every expired row before deleting the first one: on three
     * years of notifications that is an out-of-memory error, at night, with nobody watching.
     * Flushing every `n` rows does not help — a flush empties the pending deletes, not the unit
     * of work, and the hydrated entities pile up until the last one.
     *
     * The cursor is the identifier (`e.id > :lastId`), not an offset: `LIMIT/OFFSET` walks past
     * rows that the previous batch has just deleted, and every batch would skip as many rows as
     * it removed. The cursor also makes `--dry-run` terminate — nothing is deleted there, so an
     * unmoved window would loop forever.
     *
     * ⚠️ The cursor is the identifier's RAW value, bound with its Doctrine type. An object identifier
     * (a Uuid) read as a scalar stayed `null`: on rows the condition keeps, every batch read the same
     * window, and the purge never ended — holding the Messenger worker that runs the scheduler until
     * systemd killed it. Bound untyped, a Uuid stored as BINARY(16) would compare as text. A window
     * that does not move is now an error, never an endless loop.
     *
     * @param class-string $className
     */
    private function purgeOne(
        SymfonyStyle $io,
        string $className,
        string $shortName,
        Purgeable $purgeable,
        ?ExpressionLanguage $expressionLanguage,
        bool $dryRun,
    ): int {
        $threshold = Clock::now($this->interval($purgeable));
        $metadata = $this->manager->getClassMetadata($className);
        $idType = $metadata->hasField('id') ? $metadata->getTypeOfField('id') : null;
        $count = 0;
        $lastId = null;

        while (true) {
            $batch = $this->batch($className, $purgeable->field, $threshold, $lastId, $idType);

            if ([] === $batch) {
                break;
            }

            $previousCursor = null !== $lastId ? self::scalarOf($lastId) : null;

            /** @var list<array{id: int|string|null, organizationId: int|null}> $purged */
            $purged = [];

            foreach ($batch as $entity) {
                // Read before anything else: the cursor must advance even on a row the
                // condition keeps, otherwise the next batch reads the same window forever.
                $lastId = self::identifierOf($metadata, $entity);

                if ('' !== $purgeable->condition
                    && null !== $expressionLanguage
                    && true !== (bool) $expressionLanguage->evaluate($purgeable->condition, ['entity' => $entity])
                ) {
                    continue;
                }

                ++$count;

                if ($dryRun) {
                    $io->text(\sprintf('  [DRY-RUN] Would purge %s#%s', $shortName, self::scalarOf($lastId) ?? '?'));

                    continue;
                }

                // Collected before the remove: once flushed the entity is detached, and the
                // event has to name a row that no longer exists.
                $purged[] = ['id' => self::scalarOf($lastId), 'organizationId' => self::organizationOf($entity)];
                $this->manager->remove($entity);
            }

            if (null !== $previousCursor && $previousCursor === self::scalarOf($lastId)) {
                throw new \LogicException(\sprintf('%s: the purge cursor did not move past %s — the same rows would be read forever.', $shortName, $previousCursor));
            }

            if (!$dryRun && [] !== $purged) {
                $this->manager->flush();
            }

            // The batch is gone from memory here, and only here: the events below carry
            // scalars, never the entities they name.
            $this->manager->clear();

            foreach ($purged as $row) {
                $this->eventDispatcher->dispatch(
                    new EntityPurgedEvent(
                        entityClass: $className,
                        entityShortName: $shortName,
                        entityId: $row['id'],
                        organizationId: $row['organizationId'],
                        interval: $this->interval($purgeable),
                        condition: $purgeable->condition,
                    ),
                    EntityPurgedEvent::NAME,
                );
            }
        }

        if ($count > 0) {
            $io->info(\sprintf(
                '%s: %d entities %s (field: %s, interval: %s%s)',
                $shortName,
                $count,
                $dryRun ? 'to purge' : 'purged',
                $purgeable->field,
                $this->interval($purgeable),
                '' !== $purgeable->condition ? ', condition: '.$purgeable->condition : '',
            ));
        } elseif ($dryRun) {
            $this->nothingToPurge($io, $shortName, $purgeable);
        }

        return $count;
    }

    /**
     * The purge policies, in metadata order, optionally narrowed to one entity.
     *
     * @return list<array{0: \Doctrine\ORM\Mapping\ClassMetadata<object>, 1: string, 2: Purgeable}>
     */
    private function policies(?string $entityFilter): array
    {
        $policies = [];

        foreach ($this->manager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $reflection = new \ReflectionClass($metadata->getName());
            if (null !== $entityFilter && $reflection->getShortName() !== $entityFilter) {
                continue;
            }
            foreach ($reflection->getAttributes(Purgeable::class) as $attribute) {
                $policies[] = [$metadata, $reflection->getShortName(), $attribute->newInstance()];
            }
        }

        return $policies;
    }

    /**
     * ⚠️ **Bulk**: identifiers in batches, one `DELETE ... WHERE id IN (...)` per batch — no row is hydrated, so a
     * million audit lines take ten thousand statements, not a million, in constant memory. Only reached for a
     * policy {@see BulkPurgeGuard} accepted: nothing the ORM would do on remove is skipped. Database cascades apply.
     *
     * The purge event is still dispatched once per row, with the organisation read in the same query.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $metadata
     */
    private function purgeBulk(SymfonyStyle $io, \Doctrine\ORM\Mapping\ClassMetadata $metadata, string $shortName, Purgeable $purgeable, bool $dryRun): int
    {
        $className = $metadata->getName();
        $threshold = Clock::now($this->interval($purgeable));
        $organization = match (true) {
            $metadata->hasField('organizationId') => 'e.organizationId',
            $metadata->hasAssociation('organization') => 'IDENTITY(e.organization)',
            default => null,
        };
        $count = 0;
        $batches = 0;
        $lastId = null;

        while (true) {
            $builder = $this->manager->createQueryBuilder()
                ->select('e.id AS id'.(null !== $organization ? ', '.$organization.' AS organizationId' : ''))
                ->from($className, 'e')
                ->where(\sprintf('e.%s < :threshold', $purgeable->field))
                ->setParameter('threshold', $threshold)
                ->orderBy('e.id', \SortDirection::Ascending)
                ->setMaxResults($this->batchSize);
            if (null !== $lastId) {
                $builder->andWhere('e.id > :lastId')->setParameter('lastId', $lastId);
            }

            /** @var list<array{id: int|string, organizationId?: int|string|null}> $rows */
            $rows = $builder->getQuery()->getScalarResult();
            if ([] === $rows) {
                break;
            }

            $ids = array_map(static fn (array $row): int|string => $row['id'], $rows);
            $lastId = end($ids);
            $count += \count($ids);
            ++$batches;

            if ($dryRun) {
                continue;
            }

            $this->manager->createQuery(\sprintf('DELETE FROM %s e WHERE e.id IN (:ids)', $className))
                ->setParameter('ids', $ids)
                ->execute();

            foreach ($rows as $row) {
                $this->eventDispatcher->dispatch(
                    new EntityPurgedEvent(
                        entityClass: $className,
                        entityShortName: $shortName,
                        entityId: $row['id'],
                        organizationId: isset($row['organizationId']) && is_numeric($row['organizationId']) ? (int) $row['organizationId'] : null,
                        interval: $this->interval($purgeable),
                    ),
                    EntityPurgedEvent::NAME,
                );
            }
        }

        if ($count > 0) {
            $io->info(\sprintf('%s: %d entities %s in bulk (%d batches, field: %s, interval: %s)', $shortName, $count, $dryRun ? 'to purge' : 'purged', $batches, $purgeable->field, $this->interval($purgeable)));
        } elseif ($dryRun) {
            $this->nothingToPurge($io, $shortName, $purgeable);
        }

        return $count;
    }

    /**
     * A dry run names EVERY policy, even one with nothing to purge today: it is the retention table of the
     * application, read from the code — what a privacy register checks against (`core:purge --dry-run`).
     */
    private function nothingToPurge(SymfonyStyle $io, string $shortName, Purgeable $purgeable): void
    {
        $io->text(\sprintf(
            '%s: nothing to purge (field: %s, interval: %s%s)',
            $shortName,
            $purgeable->field,
            $this->interval($purgeable),
            '' !== $purgeable->condition ? ', condition: '.$purgeable->condition : '',
        ));
    }

    /**
     * One window of expired rows, ordered by identifier and starting after the last one seen.
     *
     * @return list<object>
     */
    /**
     * The interval as the purge applies it. An attribute argument must be a constant, so a
     * retention an operator changes (an audit trail kept 18 months, then 12) is written as a
     * parameter — `#[Purgeable(field: 'createdAt', interval: '%app.retention%')]` — and resolved
     * here, at run time: a parameter fed by `%env(...)%` then changes the purge with no rebuild
     * and no migration.
     */
    private function interval(Purgeable $purgeable): string
    {
        if (null === $this->parameters || !str_contains($purgeable->interval, '%')) {
            return $purgeable->interval;
        }

        $resolved = $this->parameters->resolveValue($purgeable->interval);

        if (!\is_string($resolved) || '' === trim($resolved)) {
            throw new \LogicException(\sprintf('The purge interval "%s" does not resolve to a non-empty string.', $purgeable->interval));
        }

        return $resolved;
    }

    private function batch(string $className, string $field, \DateTimeImmutable $threshold, mixed $lastId, ?string $idType): array
    {
        $builder = $this->manager->createQueryBuilder()
            ->select('e')
            ->from($className, 'e')
            ->where(\sprintf('e.%s < :threshold', $field))
            ->setParameter('threshold', $threshold)
            ->orderBy('e.id', \SortDirection::Ascending)
            ->setMaxResults($this->batchSize);

        if (null !== $lastId) {
            $builder->andWhere('e.id > :lastId')->setParameter('lastId', $lastId, $idType);
        }

        $rows = $builder->getQuery()->getResult();

        return \is_array($rows) ? array_values(array_filter($rows, \is_object(...))) : [];
    }

    /**
     * The identifier as the entity holds it — an int, a string, or an object such as a Uuid —
     * read through the mapping rather than a `getId()` the entity may type as it likes.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $metadata
     */
    private static function identifierOf(\Doctrine\ORM\Mapping\ClassMetadata $metadata, object $entity): mixed
    {
        return $metadata->hasField('id') ? $metadata->getFieldValue($entity, 'id') : null;
    }

    /** The identifier as an event and a log line carry it: a Uuid becomes its string form. */
    private static function scalarOf(mixed $id): int|string|null
    {
        return match (true) {
            \is_int($id), \is_string($id) => $id,
            $id instanceof \Stringable => (string) $id,
            default => null,
        };
    }

    private static function organizationOf(object $entity): ?int
    {
        if (!method_exists($entity, 'getOrganizationId')) {
            return null;
        }

        $id = $entity->getOrganizationId();

        return \is_int($id) ? $id : null;
    }
}
