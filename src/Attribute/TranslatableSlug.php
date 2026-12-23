<?php

namespace Wexample\SymfonyTranslations\Attribute;

use Attribute;

/**
 * The slug of an entity, one per language: made from its translated title
 * the first time it is asked for in a language, then kept — an address once
 * shared keeps leading where it led, whatever the translation of the title
 * becomes. Until the title is translated — a draft, an engine failing —,
 * the entity's own slug serves (SlugTranslationService).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class TranslatableSlug
{
    /**
     * @param string $field The slug's field
     * @param string $from  The #[Translatable] field it is made from
     */
    public function __construct(
        public readonly string $field = 'slug',
        public readonly string $from = 'title',
    ) {
    }
}
