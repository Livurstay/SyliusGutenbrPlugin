<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\CatalogPromotionInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use SyliusGutenbrPlugin\EventListener\GutenbrGenerationDraftListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class GutenbrGenerationDraftListenerTest extends TestCase
{
    /**
     * @param class-string<object> $resourceClass
     */
    #[DataProvider('resourceTypes')]
    public function testPersistsDraftGenerationsWithTheCreatedResourceIdAfterFlush(string $resourceType, string $resourceClass): void
    {
        $draftId = str_repeat('a', 32);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('gutenbr.pending_generations', [
            $resourceType => [
                $draftId => [[
                    'locale' => 'fr_FR',
                    'lang' => 'FR',
                    'service_code' => 'DESC01',
                    'input_payload' => ['topic' => 'Shoes'],
                    'input_hash' => hash('sha256', '{"topic":"Shoes"}'),
                    'raw_response' => [['result' => 'Generated copy']],
                    'cost' => 12,
                    'writer_code' => 'WRITER01',
                    'channel_id' => 7,
                    'request_key' => str_repeat('b', 32),
                ]],
            ],
        ]);
        $request = Request::create('/admin/' . $resourceType . '/new', 'POST', ['_gutenbr_draft_id' => $draftId]);
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $listener = new GutenbrGenerationDraftListener($requestStack);

        $resource = $this->createMock($resourceClass);
        $resource->method('getId')->willReturn(42);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $channel = $this->createMock(ChannelInterface::class);
        $attempt = new GutenbrGenerationAttempt(str_repeat('b', 32), $channel, 'DESC01', $resourceType, null, $draftId, 17);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with(['attemptKey' => str_repeat('b', 32)])->willReturn($attempt);
        $entityManager->method('getRepository')->with(GutenbrGenerationAttempt::class)->willReturn($repository);
        $entityManager->expects(self::once())->method('getReference')->with(ChannelInterface::class, 7)->willReturn($channel);
        $entityManager->expects(self::once())->method('persist')->with(self::callback(
            static function (GutenbrGeneration $generation) use ($resourceType): bool {
                return $generation->getResourceType() === $resourceType &&
                    $generation->getResourceId() === 42 &&
                    $generation->getServiceCode() === 'DESC01' &&
                    $generation->getResponses() === ['Generated copy'];
            },
        ));
        $entityManager->expects(self::once())->method('flush');

        $listener->postPersist(new PostPersistEventArgs($resource, $entityManager));
        self::assertArrayHasKey($draftId, $session->get('gutenbr.pending_generations')[$resourceType]);

        $listener->postFlush(new PostFlushEventArgs($entityManager));

        self::assertSame([], $session->get('gutenbr.pending_generations'));
        self::assertInstanceOf(GutenbrGeneration::class, $attempt->getGeneration());
        self::assertSame(42, $attempt->getGeneration()->getResourceId());
        $requestStack->pop();
    }

    /**
     * @return iterable<string, array{string, class-string<object>}>
     */
    public static function resourceTypes(): iterable
    {
        yield 'product' => ['product', ProductInterface::class];
        yield 'taxon' => ['taxon', TaxonInterface::class];
        yield 'catalog promotion' => ['catalog_promotion', CatalogPromotionInterface::class];
    }

    public function testDoesNotConsumeDraftGenerationsWhenTheRequestHasNoMatchingDraftId(): void
    {
        $draftId = str_repeat('b', 32);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('gutenbr.pending_generations', ['product' => [$draftId => [['service_code' => 'DESC01']]]]);
        $request = Request::create('/admin/products/new', 'POST');
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $listener = new GutenbrGenerationDraftListener($requestStack);
        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(42);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $listener->postPersist(new PostPersistEventArgs($product, $entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));

        self::assertArrayHasKey($draftId, $session->get('gutenbr.pending_generations')['product']);
        $requestStack->pop();
    }

    public function testFailedFlushKeepsDraftEntriesForRetry(): void
    {
        $draftId = str_repeat('a', 32);
        $entry = ['channel_id' => 7, 'service_code' => 'DESC01', 'locale' => '', 'lang' => '', 'input_payload' => [], 'input_hash' => hash('sha256', '[]'), 'raw_response' => [], 'request_key' => str_repeat('b', 32)];
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('gutenbr.pending_generations', ['product' => [$draftId => [$entry]]]);
        $request = Request::create('/', 'POST', ['_gutenbr_draft_id' => $draftId]);
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $listener = new GutenbrGenerationDraftListener($stack);
        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(42);
        $em = $this->createMock(EntityManagerInterface::class);
        $channel = $this->createMock(ChannelInterface::class);
        $em->method('getReference')->willReturn($channel);
        $attempt = new GutenbrGenerationAttempt(str_repeat('b', 32), $channel, 'DESC01', 'product', null, $draftId, 17);
        $attempt->markSucceeded([]);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($attempt);
        $em->method('getRepository')->willReturn($repository);
        $em->method('flush')->willThrowException(new \RuntimeException('storage error'));

        $listener->postPersist(new PostPersistEventArgs($product, $em));
        $listener->postFlush(new PostFlushEventArgs($em));

        self::assertSame(['product' => [$draftId => [$entry]]], $session->get('gutenbr.pending_generations'));
        self::assertSame(GutenbrGenerationAttempt::SUCCEEDED, $attempt->getStatus());
        self::assertSame([], $attempt->getResponse());
    }
}
