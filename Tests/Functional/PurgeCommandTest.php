<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Jul6Art\CoreBundle\Command\PurgeCommand;
use Jul6Art\CoreBundle\Event\EntityPurgedEvent;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\BulkPurgeableEntry;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\BulkPurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\ConditionalPurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\ParametrisedPurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\PurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\RepeatablePurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\UuidConditionalPurgeableLog;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\Widget;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;

/**
 * The purge against a real database. Row counts are read through raw SQL so the ORM identity
 * map cannot mask a missing — or an unwanted — delete.
 */
#[CoversNothing]
final class PurgeCommandTest extends AbstractFunctionalTestCase
{
    private ContainerInterface $container;
    private EntityManagerInterface $entityManager;

    /** @var list<EntityPurgedEvent> */
    private array $events = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->events = [];
        $this->container = $this->boot('test', ['purge' => ['batch_size' => 3, 'aliases' => ['legacy:purge']]], withOrm: true);

        $entityManager = $this->container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        new SchemaTool($this->entityManager)->createSchema([
            $this->entityManager->getClassMetadata(Widget::class),
            $this->entityManager->getClassMetadata(PurgeableLog::class),
            $this->entityManager->getClassMetadata(ConditionalPurgeableLog::class),
            $this->entityManager->getClassMetadata(UuidConditionalPurgeableLog::class),
            $this->entityManager->getClassMetadata(RepeatablePurgeableLog::class),
            $this->entityManager->getClassMetadata(ParametrisedPurgeableLog::class),
            $this->entityManager->getClassMetadata(BulkPurgeableLog::class),
            $this->entityManager->getClassMetadata(BulkPurgeableEntry::class),
        ]);
        // ⚠️ SQLite enforces foreign keys only when asked: the database cascade is what bulk relies on.
        $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');

        $dispatcher = $this->container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(
            EntityPurgedEvent::NAME,
            function (EntityPurgedEvent $event): void { $this->events[] = $event; }
        );
    }

    public function testItPurgesRowsOlderThanTheRetentionAndKeepsTheRest(): void
    {
        $this->log('-4 months');
        $this->log('-2 months');

        $tester = $this->runPurge([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, $this->countRows('purgeable_log'));
        self::assertStringContainsString('1 entities purged', $tester->getDisplay());
    }

    /**
     * ⚠️ La purge tourne la nuit, sur trois ans de lignes, sans personne pour la regarder : elle
     * doit tenir en MÉMOIRE CONSTANTE. Le lot ne suffit pas à le garantir — un `flush()` par
     * paquet vide les suppressions en attente, pas l'unité de travail, et les entités hydratées
     * s'y accumulent jusqu'à la dernière.
     *
     * Le test mesure donc la taille de l'unité de travail À CHAQUE `flush()` : avec un
     * chargement en une fois, elle porte les dix lignes dès le premier ; par lots, elle n'en
     * porte jamais plus que la taille du paquet.
     */
    public function testThePurgeNeverHoldsMoreThanOneBatchInMemory(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->log('-4 months');
        }

        $this->entityManager->clear();

        $probe = new class {
            /** @var list<int> */
            public array $sizes = [];

            public function postFlush(PostFlushEventArgs $args): void
            {
                $this->sizes[] = $args->getObjectManager()->getUnitOfWork()->size();
            }
        };
        $this->entityManager->getEventManager()->addEventListener([Events::postFlush], $probe);

        $tester = $this->runPurge([]);

        self::assertSame(0, $this->countRows('purgeable_log'));
        self::assertNotSame([], $probe->sizes, 'La purge doit avoir vidé au moins une fois.');
        self::assertLessThanOrEqual(
            3,
            max($probe->sizes),
            \sprintf(
                "L'unité de travail a porté %d entités à la fois pour un lot de 3 : la purge charge "
                .'tout en mémoire avant de supprimer.',
                max($probe->sizes),
            ),
        );
        self::assertStringContainsString('10 entities purged', $tester->getDisplay());
    }

    public function testAnEntityWithoutAPolicyIsNeverTouched(): void
    {
        $this->entityManager->persist(new Widget('kept'));
        $this->entityManager->flush();

        $this->runPurge([]);

        self::assertSame(1, $this->countRows('widget'));
    }

    public function testNothingToPurgeIsReportedAsASuccess(): void
    {
        $this->log('-2 months');

        $tester = $this->runPurge([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Nothing to purge', $tester->getDisplay());
    }

    // ── --dry-run ─────────────────────────────────────────────────────────

    public function testDryRunDeletesNothingAndSaysWhatItWould(): void
    {
        $this->log('-4 months');

        $tester = $this->runPurge(['--dry-run' => true]);

        self::assertSame(1, $this->countRows('purgeable_log'));
        self::assertStringContainsString('DRY-RUN', $tester->getDisplay());
        self::assertStringContainsString('would be purged', $tester->getDisplay());
    }

    /** A dry run is the application's retention table: every policy, with its retention, even with nothing to purge. */
    public function testDryRunNamesEveryPolicyWithItsRetention(): void
    {
        $display = $this->runPurge(['--dry-run' => true])->getDisplay();

        foreach ([
            'PurgeableLog: nothing to purge (field: createdAt, interval: -3 months)',
            'ConditionalPurgeableLog: nothing to purge (field: createdAt, interval: -1 month, condition: entity.isObsolete())',
            'RepeatablePurgeableLog: nothing to purge (field: createdAt, interval: -2 years)',
            'RepeatablePurgeableLog: nothing to purge (field: deletedAt, interval: -1 week)',
            'BulkPurgeableLog: nothing to purge (field: createdAt, interval: -3 months)',
        ] as $line) {
            self::assertStringContainsString($line, $display);
        }
    }

    /** A real run stays quiet about the policies with nothing to purge. */
    public function testARealRunNamesOnlyWhatItPurged(): void
    {
        self::assertStringNotContainsString('nothing to purge (', $this->runPurge([])->getDisplay());
    }

    /** A dry run must not tell an audit trail that rows were purged. */
    public function testDryRunDispatchesNoEvent(): void
    {
        $this->log('-4 months');

        $this->runPurge(['--dry-run' => true]);

        self::assertSame([], $this->events);
    }

    // ── --entity ──────────────────────────────────────────────────────────

    public function testTheEntityOptionRestrictsThePurge(): void
    {
        $this->log('-4 months');
        $this->conditionalLog('-2 months', obsolete: true);

        $this->runPurge(['--entity' => 'ConditionalPurgeableLog']);

        self::assertSame(1, $this->countRows('purgeable_log'), 'The unrelated entity must survive.');
        self::assertSame(0, $this->countRows('conditional_purgeable_log'));
    }

    public function testAnUnknownEntityPurgesNothing(): void
    {
        $this->log('-4 months');

        $tester = $this->runPurge(['--entity' => 'NoSuchEntity']);

        self::assertSame(1, $this->countRows('purgeable_log'));
        self::assertStringContainsString('Nothing to purge', $tester->getDisplay());
    }

    // ── condition ExpressionLanguage ──────────────────────────────────────

    public function testTheConditionNarrowsThePurgeBeyondAge(): void
    {
        $this->conditionalLog('-2 months', obsolete: true);
        $this->conditionalLog('-2 months', obsolete: false);

        $this->runPurge([]);

        self::assertSame(1, $this->countRows('conditional_purgeable_log'), 'A row that is old but not obsolete must survive.');
    }

    /**
     * ⚠️ Un identifiant OBJET (Uuid) : le curseur doit passer les lignes que la condition garde. Lu
     * comme un scalaire, il restait à null, et chaque lot relisait la même fenêtre — une purge sans
     * fin, qui bloquait le worker Messenger du Scheduler jusqu'à son SIGKILL (constaté en
     * production le 2026-10-30 : des chandeliers d'un an, gardés, sous un identifiant Uuid).
     */
    public function testTheCursorStepsOverKeptRowsWithAnObjectIdentifier(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->uuidLog('-2 months', obsolete: false);
        }
        $purged = $this->uuidLog('-2 months', obsolete: true);
        $this->uuidLog('-2 months', obsolete: true);

        $tester = $this->runPurge(['--entity' => 'UuidConditionalPurgeableLog']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(7, $this->countRows('uuid_conditional_purgeable_log'), 'Only the obsolete rows go.');
        self::assertCount(2, $this->events);
        self::assertContains(
            $purged->toRfc4122(),
            array_map(static fn (EntityPurgedEvent $event): int|string|null => $event->getEntityId(), $this->events),
            'The event names the purged row by its identifier as a string.',
        );
    }

    /** Nothing is deleted in a dry run: only the cursor moves the window forward. */
    public function testADryRunEndsWithAnObjectIdentifier(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->uuidLog('-2 months', obsolete: $i < 2);
        }

        $tester = $this->runPurge(['--entity' => 'UuidConditionalPurgeableLog', '--dry-run' => true]);

        self::assertSame(7, $this->countRows('uuid_conditional_purgeable_log'));
        self::assertStringContainsString('2 entities would be purged', $tester->getDisplay());
    }

    // ── attribut répétable ────────────────────────────────────────────────

    public function testBothPoliciesOfARepeatableAttributeApply(): void
    {
        $this->repeatableLog('-3 years', null);                 // trop vieux → politique 1
        $this->repeatableLog('-1 day', '-2 weeks');             // supprimé depuis longtemps → politique 2
        $this->repeatableLog('-1 day', null);                   // ni l'un ni l'autre

        $this->runPurge([]);

        self::assertSame(1, $this->countRows('repeatable_purgeable_log'));
    }

    // ── événements ────────────────────────────────────────────────────────

    public function testOneEventIsDispatchedPerPurgedRowWithItsContext(): void
    {
        $log = $this->log('-4 months', organizationId: 7);
        $id = $log->getId();
        $this->log('-5 months');

        $this->runPurge([]);

        self::assertCount(2, $this->events);

        $matching = array_values(array_filter($this->events, static fn (EntityPurgedEvent $e): bool => $e->getEntityId() === $id));
        self::assertCount(1, $matching);
        self::assertSame(PurgeableLog::class, $matching[0]->getEntityClass());
        self::assertSame('PurgeableLog', $matching[0]->getEntityShortName());
        self::assertSame(7, $matching[0]->getOrganizationId());
        self::assertSame('-3 months', $matching[0]->getInterval());
    }

    /** An entity with no tenant accessor simply reports none. */
    public function testAnEntityWithoutATenantAccessorReportsNoOrganization(): void
    {
        $this->conditionalLog('-2 months', obsolete: true);

        $this->runPurge([]);

        self::assertCount(1, $this->events);
        self::assertNull($this->events[0]->getOrganizationId());
    }

    // ── verrou ────────────────────────────────────────────────────────────

    /**
     * A scheduled command must never run twice at once, and a prevented concurrent run is not
     * a failure: the cron should not page anyone.
     */
    public function testASecondInstanceExitsSuccessfullyWithoutPurging(): void
    {
        $this->log('-4 months');

        $factory = $this->container->get('lock.factory');
        self::assertInstanceOf(LockFactory::class, $factory);
        $held = $factory->createLock('core:purge', 3600);
        self::assertTrue($held->acquire());

        try {
            $tester = $this->runPurge([]);

            self::assertSame(0, $tester->getStatusCode());
            self::assertStringContainsString('Another instance is already running', $tester->getDisplay());
            self::assertSame(1, $this->countRows('purgeable_log'), 'The concurrent run must not have purged anything.');
        } finally {
            $held->release();
        }
    }

    // ── gestionnaire nommé ───────────────────────────────────────────────

    /**
     * An application mounted in another's kernel keeps its entities in its own entity manager: `--manager` purges
     * those, and never touches the default one's.
     */
    public function testANamedEntityManagerIsPurgedInsteadOfTheDefaultOne(): void
    {
        $this->log('-4 months');
        $this->log('-2 months');

        $default = $this->createMock(EntityManagerInterface::class);
        $default->expects(self::never())->method(self::anything());
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerNames')->willReturn(['default' => 'doctrine.orm.default_entity_manager', 'apps_shop' => 'doctrine.orm.apps_shop_entity_manager']);
        $registry->method('getManager')->willReturnCallback(fn (?string $name): EntityManagerInterface => 'apps_shop' === $name ? $this->entityManager : $default);
        $factory = $this->container->get('lock.factory');
        self::assertInstanceOf(LockFactory::class, $factory);
        $dispatcher = $this->container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $tester = new CommandTester(new PurgeCommand($default, $factory, $dispatcher, registry: $registry));
        $tester->execute(['--manager' => 'apps_shop', '--entity' => 'PurgeableLog']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, $this->countRows('purgeable_log'));
        self::assertStringContainsString('1 entities purged', $tester->getDisplay());
    }

    public function testAnEntityManagerThatDoesNotExistIsRefused(): void
    {
        $this->log('-4 months');

        $tester = $this->runPurge(['--manager' => 'elsewhere']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('No entity manager "elsewhere" to purge.', $tester->getDisplay());
        self::assertSame(1, $this->countRows('purgeable_log'), 'Nothing purged.');
    }

    // ── lots ──────────────────────────────────────────────────────────────

    /** More rows than the batch size, to exercise the intermediate flushes. */
    public function testItPurgesMoreRowsThanOneBatch(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->log('-4 months');
        }

        $this->runPurge([]);

        self::assertSame(0, $this->countRows('purgeable_log'));
        self::assertCount(7, $this->events);
    }

    // ── enregistrement conditionnel ───────────────────────────────────────

    /**
     * The command needs the entity manager; registering it unconditionally would break the
     * container of every application that installs the bundle without the ORM.
     */
    /** A project renaming the command keeps its deployed crontab working through an alias. */
    public function testTheConfiguredAliasIsApplied(): void
    {
        $command = $this->container->get(PurgeCommand::class);
        self::assertInstanceOf(PurgeCommand::class, $command);

        self::assertSame(['legacy:purge'], $command->getAliases());
    }

    public function testTheCommandIsNotRegisteredWithoutTheOrm(): void
    {
        self::assertFalse($this->boot()->has(PurgeCommand::class));
    }

    /**
     * ⚠️ An interval may name a container parameter (`%app.retention%`): a retention is an
     * operational setting, and an attribute argument can only be a constant. Before 3.2 the
     * string reached `new \DateTimeImmutable()` as is, and the purge died on it.
     */
    public function testAnIntervalNamingAParameterIsResolved(): void
    {
        $this->parametrisedLog('-2 months');
        $this->parametrisedLog('-2 weeks');

        $tester = $this->runPurge(['--entity' => 'ParametrisedPurgeableLog']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(1, $this->countRows('parametrised_purgeable_log'));
        // The console wraps its lines: compare on collapsed whitespace.
        self::assertStringContainsString('interval: -1 month', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * ⚠️ Changing the value changes the purge, with no rebuild and no migration: the parameter
     * is fed by an environment variable, read when the command runs.
     */
    public function testChangingTheParameterChangesThePurgeWithoutARebuild(): void
    {
        $this->parametrisedLog('-2 months');
        $this->parametrisedLog('-2 weeks');

        $previous = getenv('CORE_TEST_RETENTION');
        putenv('CORE_TEST_RETENTION=-1 week');
        $_ENV['CORE_TEST_RETENTION'] = $_SERVER['CORE_TEST_RETENTION'] = '-1 week';

        try {
            $tester = $this->runPurge(['--entity' => 'ParametrisedPurgeableLog']);
        } finally {
            false === $previous ? putenv('CORE_TEST_RETENTION') : putenv('CORE_TEST_RETENTION='.$previous);
            unset($_ENV['CORE_TEST_RETENTION'], $_SERVER['CORE_TEST_RETENTION']);
        }

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(0, $this->countRows('parametrised_purgeable_log'), 'A week of retention keeps neither row.');
    }

    private function parametrisedLog(string $age): void
    {
        $this->entityManager->persist(new ParametrisedPurgeableLog(new \DateTimeImmutable($age)));
        $this->entityManager->flush();
    }

    /**
     * ⚠️ Bulk: one DELETE per batch of identifiers, never one per row — and the DATABASE cascade still applies.
     */
    public function testBulkDeletesByBatchAndKeepsTheDatabaseCascade(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $old = new BulkPurgeableLog(new \DateTimeImmutable('-4 months'), 42);
            $this->entityManager->persist($old);
            $this->entityManager->persist(new BulkPurgeableEntry($old));
        }
        $kept = new BulkPurgeableLog(new \DateTimeImmutable('-1 month'));
        $this->entityManager->persist($kept);
        $this->entityManager->persist(new BulkPurgeableEntry($kept));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $tester = $this->runPurge(['--entity' => 'BulkPurgeableLog']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(1, $this->countRows('bulk_purgeable_log'));
        self::assertSame(1, $this->countRows('bulk_purgeable_entry'), 'The database cascade took the children of the purged rows.');
        self::assertCount(7, $this->events, 'One event per purged row, bulk or not.');
        self::assertSame(42, $this->events[0]->getOrganizationId());
        self::assertStringContainsString('7 entities purged', $tester->getDisplay());

        // Idempotent: a second run finds nothing.
        $again = $this->runPurge(['--entity' => 'BulkPurgeableLog']);
        self::assertStringContainsString('Nothing to purge', $again->getDisplay());
    }

    /** Bulk reads identifiers in batches: with a batch of 3, seven rows take three DELETE statements. */
    public function testBulkIssuesOneDeletePerBatch(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->entityManager->persist(new BulkPurgeableLog(new \DateTimeImmutable('-4 months')));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $command = $this->container->get(PurgeCommand::class);
        self::assertInstanceOf(PurgeCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute(['--entity' => 'BulkPurgeableLog'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertStringContainsString('BulkPurgeableLog: 7 entities purged in bulk (3 batches', $tester->getDisplay());
        self::assertSame(0, $this->countRows('bulk_purgeable_log'));
    }

    public function testBulkDryRunDeletesNothing(): void
    {
        $this->entityManager->persist(new BulkPurgeableLog(new \DateTimeImmutable('-4 months')));
        $this->entityManager->flush();

        $tester = $this->runPurge(['--entity' => 'BulkPurgeableLog', '--dry-run' => true]);

        self::assertSame(1, $this->countRows('bulk_purgeable_log'));
        self::assertStringContainsString('1 entities would be purged', $tester->getDisplay());
        self::assertSame([], $this->events);
    }

    /** @param array<string, mixed> $input */
    private function runPurge(array $input): CommandTester
    {
        $command = $this->container->get(PurgeCommand::class);
        self::assertInstanceOf(PurgeCommand::class, $command);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    private function log(string $age, ?int $organizationId = null): PurgeableLog
    {
        $log = new PurgeableLog(new \DateTimeImmutable($age), $organizationId);
        $this->entityManager->persist($log);
        $this->entityManager->flush();

        return $log;
    }

    private function conditionalLog(string $age, bool $obsolete): void
    {
        $this->entityManager->persist(new ConditionalPurgeableLog(new \DateTimeImmutable($age), $obsolete));
        $this->entityManager->flush();
    }

    private function uuidLog(string $age, bool $obsolete): Uuid
    {
        $log = new UuidConditionalPurgeableLog(new \DateTimeImmutable($age), $obsolete);
        $this->entityManager->persist($log);
        $this->entityManager->flush();

        return $log->getId();
    }

    private function repeatableLog(string $createdAge, ?string $deletedAge): void
    {
        $this->entityManager->persist(new RepeatablePurgeableLog(
            new \DateTimeImmutable($createdAge),
            null !== $deletedAge ? new \DateTimeImmutable($deletedAge) : null,
        ));
        $this->entityManager->flush();
    }

    private function countRows(string $table): int
    {
        $count = $this->entityManager->getConnection()->executeQuery(\sprintf('SELECT COUNT(*) FROM %s', $table))->fetchOne();

        self::assertIsNumeric($count);

        return (int) $count;
    }
}
