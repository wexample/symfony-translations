<?php

namespace Wexample\SymfonyTranslations\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Wexample\SymfonyTranslations\Attribute\Translatable;
use Wexample\SymfonyTranslations\Interface\TranslationReadinessInterface;
use Wexample\SymfonyTranslations\Repository\ContentTranslationRepository;
use Wexample\SymfonyTranslations\Translation\Translator;

/**
 * Serves the #[Translatable] fields of any entity in the language asked for.
 *
 * A translation missing or made from an older source is made on the spot, all
 * the stale fields of the entity in one call to the engine, then stored: the
 * first reader in a language waits for it, the next ones read it back. The
 * entity itself is never touched, so it keeps its source text and saving it
 * never writes a translation over the original.
 *
 * A value may be made from another locale's translation rather than from the
 * entity's text: it records that locale, and is made again when that
 * translation changes.
 *
 * An engine that fails leaves the page standing: the fields are read in the
 * entity's own words, nothing is stored, and they are asked for again the next
 * time they are read.
 */
class ContentTranslationService implements ResetInterface
{
    /** @var array<class-string, string[]> */
    private array $fieldsByClass = [];

    /** @var array<string, array<string, ?string>> Per entity and locale, by field */
    private array $resolved = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentTranslationRepository $repository,
        private readonly TextTranslationService $textTranslationService,
        private readonly LocaleService $localeService,
        private readonly Translator $translator,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Read once per request: kept by a worker, a translation stored since would
     * never be seen, and the cache would grow with every record read.
     */
    public function reset(): void
    {
        $this->resolved = [];
    }

    /**
     * @return string[] The #[Translatable] properties of the class and its parents, and the fields they name
     */
    public function getTranslatableFields(string $className): array
    {
        if (isset($this->fieldsByClass[$className])) {
            return $this->fieldsByClass[$className];
        }

        $fields = [];
        $reflection = new \ReflectionClass($className);

        do {
            foreach ($reflection->getAttributes(Translatable::class) as $attribute) {
                foreach ($attribute->newInstance()->fields as $field) {
                    $fields[$field] = $field;
                }
            }

            foreach ($reflection->getProperties() as $property) {
                if (! empty($property->getAttributes(Translatable::class))) {
                    $fields[$property->getName()] = $property->getName();
                }
            }
        } while ($reflection = $reflection->getParentClass());

        return $this->fieldsByClass[$className] = array_values($fields);
    }

    public function isTranslatable(object $entity): bool
    {
        return ! empty($this->getTranslatableFields($this->getMetadata($entity)->getName()));
    }

    /**
     * @param string|null $locale The current locale if omitted
     */
    public function translateField(
        object $entity,
        string $field,
        ?string $locale = null
    ): ?string {
        return $this->translateEntity($entity, $locale)[$field]
            ?? $this->getMetadata($entity)->getFieldValue($entity, $field);
    }

    /**
     * @param bool $force Translate again what an engine already translated; values written by hand are kept
     * @param string|null $sourceLocale Translate what is stale from this locale's translation rather than
     *                                  from the entity's own text; a value keeps the locale it was made from
     * @return array<string, ?string> Every translatable field, by name
     */
    public function translateEntity(
        object $entity,
        ?string $locale = null,
        bool $force = false,
        ?string $sourceLocale = null
    ): array {
        return $this->resolveEntity($entity, $locale ?? $this->translator->getLocale(), $force, $sourceLocale, []);
    }

    /**
     * @param array<string, true> $visiting The locales being resolved above this one: a value made
     *                                      from one of them is made from the entity's text instead
     */
    private function resolveEntity(
        object $entity,
        string $locale,
        bool $force,
        ?string $sourceLocale,
        array $visiting
    ): array {
        $metadata = $this->getMetadata($entity);
        $entityClass = $metadata->getName();
        $entityId = $this->buildEntityId($metadata, $entity);
        $cacheKey = $entityClass.'#'.$entityId.'@'.$locale;

        if (! $force && null === $sourceLocale && isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey];
        }

        $sources = [];
        foreach ($this->getTranslatableFields($entityClass) as $field) {
            $sources[$field] = $metadata->getFieldValue($entity, $field);
        }

        // Nothing is sent to the engine for a language the application does not
        // read content in, whatever a request or a template asks for.
        if ($locale === $this->getSourceLocale() || ! $this->localeService->hasContentLocale($locale)) {
            return $this->resolved[$cacheKey] = $sources;
        }

        $visiting[$locale] = true;
        $rows = $this->repository->findRowsForEntity($entityClass, $entityId, $locale);
        $engine = $this->textTranslationService->getEngineName();
        $values = [];
        // Texts to translate, by the locale they are translated from, '' for the entity's own.
        $stale = [];

        foreach ($sources as $field => $source) {
            $row = $rows[$field] ?? null;

            if (null === $source || '' === $source) {
                $values[$field] = $source;

                continue;
            }

            if (null !== $row && null === $row['engine']) {
                $values[$field] = $row['value'];

                continue;
            }

            $from = $sourceLocale ?? $row['source_locale'] ?? null;
            $fromText = null;

            if (null !== $from && $from !== $this->getSourceLocale() && ! isset($visiting[$from])) {
                $fromText = $this->resolveEntity($entity, $from, false, null, $visiting)[$field];
            }

            if (null === $fromText || '' === $fromText) {
                $from = null;
                $fromText = $source;
            }

            if (null === $row
                || $force
                || $row['source_hash'] !== TextTranslationService::hashSource($fromText)
                || $row['source_locale'] !== $from
                || (PendingTextTranslator::ENGINE_NAME === $row['engine'] && PendingTextTranslator::ENGINE_NAME !== $engine)) {
                $stale[$from ?? ''][$field] = $fromText;
            } else {
                $values[$field] = $row['value'];
            }
        }

        // Not ready, nothing is sent: what is not translated yet is read in the
        // entity's own words, and asked for again the next time it is read.
        if ($entity instanceof TranslationReadinessInterface && ! $entity->isReadyForTranslation()) {
            foreach ($stale as $texts) {
                foreach (array_keys($texts) as $field) {
                    $values[$field] = $sources[$field];
                }
            }

            $stale = [];
        }

        foreach ($stale as $from => $texts) {
            $from = '' === $from ? null : $from;

            try {
                $translations = $this->textTranslationService->translate($texts, $from ?? $this->getSourceLocale(), $locale);
            } catch (\Throwable $exception) {
                $this->logger?->error('The translation engine failed, fields read in their own words.', [
                    'entity' => $entityClass,
                    'id' => $entityId,
                    'locale' => $locale,
                    'exception' => $exception,
                ]);

                foreach (array_keys($texts) as $field) {
                    $values[$field] = $sources[$field];
                }

                continue;
            }

            foreach ($translations as $field => $translation) {
                $values[$field] = $translation;
                $this->repository->saveValue(
                    $entityClass,
                    $entityId,
                    $field,
                    $locale,
                    $translation,
                    TextTranslationService::hashSource($texts[$field]),
                    $engine,
                    $from
                );
            }
        }

        // Source order, whatever the path each field took.
        return $this->resolved[$cacheKey] = array_replace($sources, $values);
    }

    /**
     * Stores a wording written by hand, which no engine run will replace.
     */
    public function setManualTranslation(
        object $entity,
        string $field,
        string $locale,
        ?string $value
    ): void {
        $metadata = $this->getMetadata($entity);
        $source = (string) $metadata->getFieldValue($entity, $field);

        $this->repository->saveValue(
            $metadata->getName(),
            $this->buildEntityId($metadata, $entity),
            $field,
            $locale,
            $value,
            TextTranslationService::hashSource($source),
            null
        );

        $this->resolved = [];
    }

    /**
     * The language content is written in.
     */
    public function getSourceLocale(): string
    {
        return $this->localeService->getDefaultLocale();
    }

    /**
     * @return class-string[] Every mapped entity having #[Translatable] fields
     */
    public function getTranslatableClasses(): array
    {
        $classes = [];

        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (! $metadata->isMappedSuperclass && ! empty($this->getTranslatableFields($metadata->getName()))) {
                $classes[] = $metadata->getName();
            }
        }

        return $classes;
    }

    private function getMetadata(object $entity): ClassMetadata
    {
        // Resolves a Doctrine proxy to the class it stands for.
        return $this->entityManager->getClassMetadata($entity::class);
    }

    /**
     * How the content_translation table names an entity: its identifier, as text.
     */
    public function getEntityId(object $entity): string
    {
        return $this->buildEntityId($this->getMetadata($entity), $entity);
    }

    private function buildEntityId(
        ClassMetadata $metadata,
        object $entity
    ): string {
        return implode('-', array_map(
            static fn (mixed $value): string => (string) $value,
            $metadata->getIdentifierValues($entity)
        ));
    }
}
