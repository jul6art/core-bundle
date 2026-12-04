<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\Persistence\ManagerRegistry;
use Jul6Art\CoreBundle\Doctrine\Type\EncryptedStringType;
use Jul6Art\CoreBundle\Security\Encryptor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Encrypts again, with the current key (`core.encryption_key`), what an entity manager's `encrypted_string` columns hold
 * under a previous one: a key that changes, or an application that moves into another's kernel, whose key is then the
 * host's.
 *
 * ```shell
 * PREVIOUS_ENCRYPTION_KEY=… bin/console core:encryption:rekey --previous-key-env=PREVIOUS_ENCRYPTION_KEY --manager=apps_shop
 * ```
 *
 * - **The previous key never travels on the command line**: the option names the environment variable that holds it, and
 *   a shell history or a process list shows the name only.
 * - **Safe to run twice**: a value the current key already opens is left as it is.
 * - **All or nothing**: every value is read first; one that neither key opens stops the run with the columns it was found
 *   in, and nothing is written. The values are written in one transaction.
 * - Through the connection, never the ORM: neither a listener nor an audit sees a value in clear.
 */
#[AsCommand(name: 'core:encryption:rekey', description: 'Encrypts again, with the current key, what an entity manager stored under a previous one')]
final class RekeyCommand extends Command
{
    public function __construct(
        private readonly Encryptor $current,
        private readonly ManagerRegistry $registry,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('previous-key-env', null, InputOption::VALUE_REQUIRED, 'The environment variable that holds the previous key (base64), never the key itself')
            ->addOption('manager', null, InputOption::VALUE_REQUIRED, 'The entity manager whose columns are encrypted again (the default one otherwise)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would be encrypted again, and write nothing');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $variable = $input->getOption('previous-key-env');
        $key = \is_string($variable) && '' !== $variable ? self::environment($variable) : null;
        if (null === $key) {
            $io->error('--previous-key-env names the environment variable that holds the previous key, and it must hold one.');

            return Command::INVALID;
        }

        $name = $input->getOption('manager');
        $manager = $this->manager(\is_string($name) && '' !== $name ? $name : null);
        if (!$manager instanceof EntityManagerInterface) {
            $io->error(\sprintf('No entity manager "%s".', \is_string($name) ? $name : ''));

            return Command::INVALID;
        }

        try {
            $previous = new Encryptor($key);
        } catch (\RuntimeException $invalid) {
            $io->error($invalid->getMessage());

            return Command::INVALID;
        }

        $connection = $manager->getConnection();
        $changes = [];
        $current = 0;
        $unreadable = [];
        foreach (self::columns($manager) as [$label, $table, $id, $column]) {
            $rows = $connection->executeQuery(\sprintf('SELECT %s AS id, %s AS stored FROM %s WHERE %s IS NOT NULL', $id, $column, $table, $column))->fetchAllAssociative();
            foreach ($rows as $row) {
                $stored = $row['stored'];
                if (!\is_string($stored) || '' === $stored) {
                    continue;
                }
                if (self::opens($this->current, $stored)) {
                    ++$current;
                    continue;
                }
                if (!self::opens($previous, $stored)) {
                    $unreadable[$label] = ($unreadable[$label] ?? 0) + 1;
                    continue;
                }
                $changes[] = [$table, $id, $column, $row['id'], $this->current->encrypt($previous->decrypt($stored))];
            }
        }

        if ([] !== $unreadable) {
            $io->error(\sprintf('Neither key opens %s: nothing was written.', implode(', ', array_map(static fn (string $label, int $count): string => \sprintf('%d value(s) of %s', $count, $label), array_keys($unreadable), $unreadable))));

            return Command::FAILURE;
        }

        if (!(bool) $input->getOption('dry-run')) {
            $connection->transactional(static function (Connection $connection) use ($changes): void {
                foreach ($changes as [$table, $id, $column, $identifier, $encrypted]) {
                    $connection->executeStatement(\sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $table, $column, $id), [$encrypted, $identifier]);
                }
            });
        }

        $io->success(\sprintf('%d value(s) %s with the current key, %d already under it.', \count($changes), (bool) $input->getOption('dry-run') ? 'would be encrypted again' : 'encrypted again', $current));

        return Command::SUCCESS;
    }

    private function manager(?string $name): ?EntityManagerInterface
    {
        if (null !== $name && !\array_key_exists($name, $this->registry->getManagerNames())) {
            return null;
        }
        $manager = $this->registry->getManager($name);

        return $manager instanceof EntityManagerInterface ? $manager : null;
    }

    /**
     * The `encrypted_string` columns of the manager's entities: their label, then their table, identifier and column, quoted.
     *
     * @return list<array{string, string, string, string}>
     */
    private static function columns(EntityManagerInterface $manager): array
    {
        $platform = $manager->getConnection()->getDatabasePlatform();
        $columns = [];
        foreach ($manager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }
            foreach ($metadata->getFieldNames() as $field) {
                if (EncryptedStringType::NAME !== $metadata->getTypeOfField($field)) {
                    continue;
                }
                $columns[] = [
                    $metadata->getName().'::$'.$field,
                    $platform->quoteSingleIdentifier($metadata->getTableName()),
                    $platform->quoteSingleIdentifier(self::identifier($metadata)),
                    $platform->quoteSingleIdentifier($metadata->getColumnName($field)),
                ];
            }
        }

        return $columns;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private static function identifier(ClassMetadata $metadata): string
    {
        try {
            return $metadata->getSingleIdentifierColumnName();
        } catch (MappingException) {
            throw new \LogicException(\sprintf('%s has a composite identifier: its encrypted columns are not encrypted again here.', $metadata->getName()));
        }
    }

    private static function opens(Encryptor $encryptor, string $stored): bool
    {
        try {
            $encryptor->decrypt($stored);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    private static function environment(string $variable): ?string
    {
        $value = $_SERVER[$variable] ?? $_ENV[$variable] ?? getenv($variable);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
