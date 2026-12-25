<?php

namespace Wexample\SymfonyTranslations\Service;

use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use ReflectionClass;
use Symfony\Component\String\Slugger\SluggerInterface;
use Wexample\SymfonyHelpers\Attribute\WorkerSafe;
use Wexample\SymfonyTranslations\Attribute\TranslatableSlug;
use Wexample\SymfonyTranslations\Repository\ContentTranslationRepository;
use Wexample\SymfonyTranslations\Translation\Translator;

/**
 * The slug of a #[TranslatableSlug] entity in each language, and the entity
 * an address names in it.
 *
 * In a language, the slug is made from the translated title the first time
 * it is asked for, unique among the slugs of its kind in that language,
 * stored in content_translation, and kept: a title translated again does not
 * move an address already shared. Until the title is translated — a draft,
 * an engine failing, a title that reads the same —, the entity's own slug
 * serves, and nothing is stored. A slug written by hand
 * (`ContentTranslationService::setManualTranslation()`) is kept the same.
 */
class SlugTranslationService
{
    private const int MAX_LENGTH = 128;

    /** @var array<class-string, ?TranslatableSlug> */
    #[WorkerSafe('What the attributes of a class say, the same for every request.')]
    private array $attributes = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentTranslationRepository $repository,
        private readonly ContentTranslationService $contentTranslationService,
        private readonly TextTranslationService $textTranslationService,
        private readonly LocaleService $localeService,
        private readonly Translator $translator,
        private readonly SluggerInterface $slugger,
    ) {
    }

    /**
     * The #[TranslatableSlug] of a class, a parent's included; null when it has none.
     *
     * @param class-string $className
     */
    public function getSlugAttribute(string $className): ?TranslatableSlug
    {
        if (array_key_exists($className, $this->attributes)) {
            return $this->attributes[$className];
        }

        $reflection = new ReflectionClass($className);

        do {
            $attribute = $reflection->getAttributes(TranslatableSlug::class)[0] ?? null;
        } while (null === $attribute && ($reflection = $reflection->getParentClass()));

        return $this->attributes[$className] = $attribute?->newInstance();
    }

    /**
     * Its slug in a language — the current one if none is given.
     */
    public function translateSlug(
        object $entity,
        ?string $locale = null
    ): string {
        $locale ??= $this->translator->getLocale();
        // An entity reached through a relation may be a proxy not loaded yet,
        // whose fields read as null until it is.
        $this->entityManager->initializeObject($entity);
        $metadata = $this->entityManager->getClassMetadata($entity::class);
        $className = $metadata->getName();
        $attribute = $this->requireSlugAttribute($className);
        $source = (string) $metadata->getFieldValue($entity, $attribute->field);

        if ($locale === $this->contentTranslationService->getSourceLocale() || ! $this->localeService->hasContentLocale($locale)) {
            return $source;
        }

        $entityId = $this->contentTranslationService->getEntityId($entity);
        $stored = $this->repository->findRowsForEntity($className, $entityId, $locale)[$attribute->field]['value'] ?? null;

        if (null !== $stored && '' !== $stored) {
            return $stored;
        }

        $title = (string) $metadata->getFieldValue($entity, $attribute->from);
        $translated = (string) $this->contentTranslationService->translateField($entity, $attribute->from, $locale);

        if ('' === $translated || $translated === $title) {
            return $source;
        }

        $base = $this->slugger->slug($translated, '-', $locale)->lower()->truncate(self::MAX_LENGTH)->trim('-')->toString();

        if ('' === $base) {
            return $source;
        }

        $slug = $this->unique($entity, $attribute, $locale, $base);
        $this->repository->saveValue(
            $className,
            $entityId,
            $attribute->field,
            $locale,
            $slug,
            TextTranslationService::hashSource($translated),
            $this->textTranslationService->getEngineName()
        );

        return $slug;
    }

    /**
     * The entity a slug names in a language — the current one if none is
     * given —; failing that, the one whose own slug it is, or whose slug it
     * is in another language: an address written in another language, or
     * before the title was translated, still leads somewhere. The caller
     * sends it on to the entity's slug in that language (`translateSlug()`)
     * when they differ.
     *
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return T|null
     */
    public function findBySlug(
        string $className,
        string $slug,
        ?string $locale = null
    ): ?object {
        $locale ??= $this->translator->getLocale();
        $field = $this->requireSlugAttribute($className)->field;

        $entity = $this->findByStoredSlug($className, $field, $slug, $locale)
            ?? $this->entityManager->getRepository($className)->findOneBy([$field => $slug]);

        return $entity ?? $this->findByStoredSlug($className, $field, $slug, null);
    }

    /**
     * @param class-string $className
     */
    private function findByStoredSlug(
        string $className,
        string $field,
        string $slug,
        ?string $locale
    ): ?object {
        $id = $this->repository->findEntityIdByValue($className, $field, $slug, $locale);

        return null === $id ? null : $this->entityManager->find($className, $id);
    }

    /**
     * `piloter-ou-subir`, then `piloter-ou-subir-2`: free among the slugs
     * of the kind in this language, and among the others' own, which serve
     * in it until they are translated.
     */
    private function unique(
        object $entity,
        TranslatableSlug $attribute,
        string $locale,
        string $base
    ): string {
        $metadata = $this->entityManager->getClassMetadata($entity::class);
        $className = $metadata->getName();
        $taken = $this->repository->findValuesStartingWith($className, $attribute->field, $locale, $base);

        $others = $this->entityManager->getRepository($className)
            ->matching(Criteria::create()->where(Criteria::expr()->startsWith($attribute->field, $base)));

        foreach ($others as $other) {
            if ($other !== $entity) {
                $taken[] = (string) $metadata->getFieldValue($other, $attribute->field);
            }
        }

        $taken = array_flip($taken);

        if (! isset($taken[$base])) {
            return $base;
        }

        for ($suffix = 2; isset($taken[$base.'-'.$suffix]); ++$suffix) {
        }

        return $base.'-'.$suffix;
    }

    /**
     * @param class-string $className
     */
    private function requireSlugAttribute(string $className): TranslatableSlug
    {
        return $this->getSlugAttribute($className)
            ?? throw new LogicException(sprintf('%s has no #[TranslatableSlug].', $className));
    }
}
