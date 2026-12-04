<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Jul6Art\CoreBundle\Command\RekeyCommand;
use Jul6Art\CoreBundle\Doctrine\Type\EncryptedStringType;
use Jul6Art\CoreBundle\Security\Encryptor;
use Jul6Art\CoreBundle\Tests\Fixtures\Entity\Gadget;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The values an application encrypted under a previous key, encrypted again under the current one: a key that changes,
 * or an application brought into another's kernel. Read through raw SQL, which the ORM would decrypt.
 */
#[CoversClass(RekeyCommand::class)]
final class RekeyCommandTest extends AbstractFunctionalTestCase
{
    /** base64 of 32 × "a": the current key. */
    private const string CURRENT = 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=';

    /** base64 of 32 × "b": the previous one. */
    private const string PREVIOUS = 'YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmI=';

    private const string VARIABLE = 'CORE_TEST_PREVIOUS_ENCRYPTION_KEY';

    private ContainerInterface $container;
    private EntityManagerInterface $entityManager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->container = $this->boot('test', ['encryption_key' => self::CURRENT], withOrm: true);
        $entityManager = $this->container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(Gadget::class)]);
        $_SERVER[self::VARIABLE] = self::PREVIOUS;
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE]);
        new \ReflectionProperty(EncryptedStringType::class, 'encryptor')->setValue(null, null);

        parent::tearDown();
    }

    public function testWhatThePreviousKeyEncryptedTheCurrentOneOpensAfterwards(): void
    {
        $this->store(new Encryptor(self::PREVIOUS)->encrypt('LU12 3456 7890'));
        $this->store(new Encryptor(self::CURRENT)->encrypt('already current'));

        $tester = $this->rekey([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 value(s) encrypted again with the current key, 1 already under it.', self::display($tester));
        self::assertSame(['LU12 3456 7890', 'already current'], array_map(new Encryptor(self::CURRENT)->decrypt(...), $this->stored()));

        $again = $this->rekey([]);
        self::assertStringContainsString('0 value(s) encrypted again with the current key, 2 already under it.', self::display($again), 'Safe to run twice.');
    }

    public function testAValueNeitherKeyOpensStopsTheRunAndNothingIsWritten(): void
    {
        $previous = new Encryptor(self::PREVIOUS)->encrypt('LU12 3456 7890');
        $this->store($previous);
        $this->store(new Encryptor(base64_encode(str_repeat('c', 32)))->encrypt('a third key'));

        $tester = $this->rekey([]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Neither key opens 1 value(s) of '.Gadget::class.'::$secret: nothing was written.', self::display($tester));
        self::assertSame($previous, $this->stored()[0], 'The readable one is left as it was.');
    }

    public function testADryRunWritesNothing(): void
    {
        $previous = new Encryptor(self::PREVIOUS)->encrypt('LU12 3456 7890');
        $this->store($previous);

        $tester = $this->rekey(['--dry-run' => true]);

        self::assertStringContainsString('1 value(s) would be encrypted again with the current key', self::display($tester));
        self::assertSame([$previous], $this->stored());
    }

    public function testThePreviousKeyIsReadFromTheEnvironmentOnly(): void
    {
        unset($_SERVER[self::VARIABLE]);

        $tester = $this->rekey([]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('--previous-key-env names the environment variable that holds the previous key', self::display($tester));
    }

    public function testAnEntityManagerThatDoesNotExistIsRefused(): void
    {
        $tester = $this->rekey(['--manager' => 'elsewhere']);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('No entity manager "elsewhere".', self::display($tester));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function rekey(array $input): CommandTester
    {
        $command = $this->container->get(RekeyCommand::class);
        self::assertInstanceOf(RekeyCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute(['--previous-key-env' => self::VARIABLE, ...$input]);

        return $tester;
    }

    /** What the command wrote, its lines joined: SymfonyStyle wraps a message at the terminal's width. */
    private static function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function store(string $encrypted): void
    {
        $this->entityManager->getConnection()->executeStatement('INSERT INTO gadget (tags, secret) VALUES (?, ?)', ['[]', $encrypted]);
    }

    /**
     * @return list<string>
     */
    private function stored(): array
    {
        /** @var list<string> $values */
        $values = $this->entityManager->getConnection()->executeQuery('SELECT secret FROM gadget ORDER BY id')->fetchFirstColumn();

        return $values;
    }
}
