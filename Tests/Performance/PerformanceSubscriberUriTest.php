<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Tests\Performance;

use Jul6Art\CoreBundle\Performance\EventSubscriber\PerformanceSubscriber;
use Jul6Art\CoreBundle\Performance\Profiler\QueryHasher;
use Jul6Art\CoreBundle\Performance\Profiler\QueryTracker;
use Jul6Art\CoreBundle\Performance\Store\PerformanceRecord;
use Jul6Art\CoreBundle\Performance\Store\PerformanceStoreInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The profiler counts requests by route: it keeps the path and the NAMES of the query parameters, never their
 * values. A search term, a token or an e-mail address typed in a query string stayed in the store and in its
 * export (`/admin/documents/search?q=<what was searched>`).
 */
#[CoversClass(PerformanceSubscriber::class)]
final class PerformanceSubscriberUriTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function requests(): iterable
    {
        yield 'no query string' => ['/admin/documents', '/admin/documents'];
        yield 'values dropped, names kept in order' => ['/admin/documents/search?q=secret&page=2', '/admin/documents/search?q&page'];
        yield 'a nested parameter keeps its name' => ['/admin/users?filter[email]=someone%40example.test', '/admin/users?filter'];
        yield 'an empty value' => ['/admin/users?q=', '/admin/users?q'];
    }

    #[DataProvider('requests')]
    public function testTheUriKeepsThePathAndTheParameterNamesOnly(string $requested, string $recorded): void
    {
        $record = $this->record(Request::create($requested));

        self::assertSame($recorded, $record->uri);
        self::assertStringNotContainsString('secret', $record->uri);
        self::assertStringNotContainsString('example', $record->uri);
    }

    private function record(Request $request): PerformanceRecord
    {
        $store = new class implements PerformanceStoreInterface {
            /** @var list<PerformanceRecord> */
            public array $records = [];

            public function append(PerformanceRecord $record): void
            {
                $this->records[] = $record;
            }

            public function list(int $limit = 500, int $offset = 0): array
            {
                return $this->records;
            }

            public function listAll(): iterable
            {
                return $this->records;
            }

            public function count(): int
            {
                return \count($this->records);
            }

            public function clear(): void
            {
                $this->records = [];
            }
        };
        $request->attributes->set('_route', 'admin_documents');
        $subscriber = new PerformanceSubscriber(new QueryTracker(new QueryHasher()), $store, true);
        $kernel = self::createStub(HttpKernelInterface::class);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('ok')));

        self::assertCount(1, $store->records);

        return $store->records[0];
    }
}
