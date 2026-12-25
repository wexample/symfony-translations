<?php

namespace Wexample\SymfonyTranslations\Tests\Unit\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Wexample\SymfonyHelpers\Service\BundleService;
use Wexample\SymfonyTranslations\Command\TranslateContentCommand;
use Wexample\SymfonyTranslations\Interface\TextTranslatorInterface;
use Wexample\SymfonyTranslations\Service\ContentTranslationService;
use Wexample\SymfonyTranslations\Service\LocaleService;
use Wexample\SymfonyTranslations\Service\TextTranslationService;
use Wexample\SymfonyTranslations\Translation\Translator;

/**
 * A run over a whole table holds one batch of it at a time: its entities, and
 * the texts the translation service read for them.
 */
class TranslateContentCommandTest extends TestCase
{
    public function testTheTextsOfABatchAreForgottenWithItsEntities(): void
    {
        $query = $this->createStub(Query::class);
        $query->method('toIterable')->willReturn(array_fill(0, 5, new \stdClass()));
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        // Five entities by batches of two: cleared after the second, after
        // the fourth, and once the table is done.
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);
        $entityManager->expects($this->exactly(3))->method('clear');

        $contentTranslationService = $this->createMock(ContentTranslationService::class);
        $contentTranslationService->method('getSourceLocale')->willReturn('en');
        $contentTranslationService->method('getTranslatableClasses')->willReturn([\stdClass::class]);
        $contentTranslationService->method('getTranslatableFields')->willReturn(['title']);
        $contentTranslationService->expects($this->exactly(5))->method('translateEntity');
        $contentTranslationService->expects($this->exactly(3))->method('reset');

        $engine = $this->createStub(TextTranslatorInterface::class);
        $engine->method('getEngineName')->willReturn('fake');

        $tester = new CommandTester(new TranslateContentCommand(
            $this->createStub(Translator::class),
            $this->createStub(BundleService::class),
            $contentTranslationService,
            new TextTranslationService($engine),
            $entityManager,
            new LocaleService('en', ['en', 'ko'], false, []),
        ));

        $this->assertSame(Command::SUCCESS, $tester->execute(['to' => ['ko'], '--batch-size' => '2']));
    }
}
