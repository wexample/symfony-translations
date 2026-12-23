<?php

namespace Wexample\SymfonyTranslations\Tests\Unit\Service;

use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Wexample\SymfonyTranslations\Attribute\TranslatableSlug;
use Wexample\SymfonyTranslations\Interface\TextTranslatorInterface;
use Wexample\SymfonyTranslations\Repository\ContentTranslationRepository;
use Wexample\SymfonyTranslations\Service\ContentTranslationService;
use Wexample\SymfonyTranslations\Service\LocaleService;
use Wexample\SymfonyTranslations\Service\SlugTranslationService;
use Wexample\SymfonyTranslations\Service\TextTranslationService;
use Wexample\SymfonyTranslations\Translation\Translator;

class SlugTranslationServiceTest extends TestCase
{
    /** @var list<SlugTranslationServiceTestArticle> */
    private array $articles = [];

    /** @var array<string, string> Titles by locale and source title, "de:Piloter ou subir" */
    private array $titles = [];

    /** @var array<string, array<string, array<string, array>>> Rows by entity id, locale and field */
    private array $rows = [];

    public function testTheSourceLanguageReadsTheEntitysOwnSlug(): void
    {
        $article = $this->article(1, 'Piloter ou subir', 'piloter-ou-subir');

        $this->assertSame('piloter-ou-subir', $this->createService()->translateSlug($article, 'fr'));
    }

    public function testAnotherLanguageMakesItFromTheTranslatedTitleOnceThenKeepsIt(): void
    {
        $article = $this->article(1, 'Piloter ou subir', 'piloter-ou-subir');
        $this->titles['de:Piloter ou subir'] = 'Steuern oder erleiden';

        $this->assertSame('steuern-oder-erleiden', $this->createService()->translateSlug($article, 'de'));
        $this->assertSame('steuern-oder-erleiden', $this->rows['1']['de']['slug']['value']);

        // The title translated again: the address stays.
        $this->titles['de:Piloter ou subir'] = 'Führen oder erleiden';
        $this->assertSame('steuern-oder-erleiden', $this->createService()->translateSlug($article, 'de'));
    }

    public function testUntilTheTitleIsTranslatedItsOwnSlugServesAndNothingIsStored(): void
    {
        $article = $this->article(1, 'Piloter ou subir', 'piloter-ou-subir');

        $this->assertSame('piloter-ou-subir', $this->createService()->translateSlug($article, 'de'));
        $this->assertArrayNotHasKey('1', $this->rows);
    }

    public function testASlugTakenInTheLanguageOrAsAnothersOwnIsNumbered(): void
    {
        $first = $this->article(1, 'Le cadrage', 'le-cadrage');
        $second = $this->article(2, 'Cadrer', 'cadrer');
        $this->article(3, 'Framing', 'framing');
        $this->titles['en:Le cadrage'] = 'Framing';
        $this->titles['en:Cadrer'] = 'Framing';

        $this->assertSame('framing-2', $this->createService()->translateSlug($first, 'en'));
        $this->assertSame('framing-3', $this->createService()->translateSlug($second, 'en'));
    }

    public function testATitleTranslatedToItsOwnSlugKeepsIt(): void
    {
        $article = $this->article(1, 'Éco-conception', 'eco-conception');
        $this->titles['en:Éco-conception'] = 'Eco-conception';

        $this->assertSame('eco-conception', $this->createService()->translateSlug($article, 'en'));
    }

    public function testAnAddressLeadsToItsEntityInItsLanguageThenAnyOther(): void
    {
        $article = $this->article(1, 'Piloter ou subir', 'piloter-ou-subir');
        $this->titles['de:Piloter ou subir'] = 'Steuern oder erleiden';
        $this->titles['en:Piloter ou subir'] = 'Steer or endure';
        $service = $this->createService();
        $service->translateSlug($article, 'de');
        $service->translateSlug($article, 'en');

        $this->assertSame($article, $service->findBySlug(SlugTranslationServiceTestArticle::class, 'steuern-oder-erleiden', 'de'));
        // Its own slug, read in a language it has another in: found, to be sent on.
        $this->assertSame($article, $service->findBySlug(SlugTranslationServiceTestArticle::class, 'piloter-ou-subir', 'de'));
        // Its slug of another language.
        $this->assertSame($article, $service->findBySlug(SlugTranslationServiceTestArticle::class, 'steer-or-endure', 'de'));
        $this->assertNull($service->findBySlug(SlugTranslationServiceTestArticle::class, 'nowhere', 'de'));
    }

    private function article(
        int $id,
        string $title,
        string $slug
    ): SlugTranslationServiceTestArticle {
        return $this->articles[] = new SlugTranslationServiceTestArticle($id, $title, $slug);
    }

    private function createService(): SlugTranslationService
    {
        $metadata = $this->createStub(ClassMetadata::class);
        $metadata->method('getName')->willReturn(SlugTranslationServiceTestArticle::class);
        $metadata->method('getFieldValue')->willReturnCallback(static fn (object $entity, string $field) => $entity->$field);

        $entityRepository = $this->createStub(EntityRepository::class);
        $entityRepository->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?object => array_values(array_filter($this->articles, static fn ($article): bool => $article->slug === $criteria['slug']))[0] ?? null
        );
        $entityRepository->method('matching')->willReturnCallback(
            fn (Criteria $criteria): SlugTranslationServiceTestCollection => new SlugTranslationServiceTestCollection($this->articles)
        );

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($metadata);
        $entityManager->method('getRepository')->willReturn($entityRepository);
        $entityManager->method('find')->willReturnCallback(
            fn (string $class, string $id): ?object => array_values(array_filter($this->articles, static fn ($article): bool => (string) $article->id === $id))[0] ?? null
        );

        $repository = $this->createStub(ContentTranslationRepository::class);
        $repository->method('findRowsForEntity')->willReturnCallback(
            fn (string $class, string $id, string $locale): array => $this->rows[$id][$locale] ?? []
        );
        $repository->method('saveValue')->willReturnCallback(
            function (string $class, string $id, string $field, string $locale, ?string $value): void {
                $this->rows[$id][$locale][$field] = ['field' => $field, 'value' => $value];
            }
        );
        $repository->method('findValuesStartingWith')->willReturnCallback(
            function (string $class, string $field, string $locale, string $base): array {
                $values = [];
                foreach ($this->rows as $locales) {
                    $value = $locales[$locale][$field]['value'] ?? '';
                    if (str_starts_with($value, $base)) {
                        $values[] = $value;
                    }
                }

                return $values;
            }
        );
        $repository->method('findEntityIdByValue')->willReturnCallback(
            function (string $class, string $field, string $value, ?string $locale): ?string {
                foreach ($this->rows as $id => $locales) {
                    foreach ($locales as $rowLocale => $fields) {
                        if ((null === $locale || $locale === $rowLocale) && ($fields[$field]['value'] ?? null) === $value) {
                            return (string) $id;
                        }
                    }
                }

                return null;
            }
        );

        $contentTranslation = $this->createStub(ContentTranslationService::class);
        $contentTranslation->method('getSourceLocale')->willReturn('fr');
        $contentTranslation->method('getEntityId')->willReturnCallback(static fn (object $entity): string => (string) $entity->id);
        $contentTranslation->method('translateField')->willReturnCallback(
            fn (object $entity, string $field, string $locale): string => $this->titles[$locale.':'.$entity->$field] ?? $entity->$field
        );

        $engine = $this->createStub(TextTranslatorInterface::class);
        $engine->method('getEngineName')->willReturn('fake');

        return new SlugTranslationService(
            $entityManager,
            $repository,
            $contentTranslation,
            new TextTranslationService($engine),
            new LocaleService('fr', ['fr', 'en', 'de'], false, []),
            $this->createStub(Translator::class),
            new AsciiSlugger(),
        );
    }
}

#[TranslatableSlug(from: 'title')]
class SlugTranslationServiceTestArticle
{
    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
    ) {
    }
}

/**
 * What a repository's matching() hands back, over a list: the criteria are
 * the service's, every article is a candidate here.
 */
class SlugTranslationServiceTestCollection extends AbstractLazyCollection implements Selectable
{
    public function __construct(
        private readonly array $items,
    ) {
    }

    public function matching(Criteria $criteria): ArrayCollection
    {
        return new ArrayCollection($this->items);
    }

    protected function doInitialize(): void
    {
        $this->collection = new ArrayCollection($this->items);
    }
}
