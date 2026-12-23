<?php

namespace Wexample\SymfonyTranslations\Attribute;

use Attribute;

/**
 * Marks entity fields as content to serve in the reader's language.
 *
 * On a property, that property. On the class, the fields it names: those it
 * holds from a parent or a trait of another package, which it cannot mark
 * where they are declared — `#[Translatable(fields: ['title', 'body'])]`.
 *
 * The field keeps its source text, written in the default locale; the other
 * languages live in the content_translation table, made the first time they
 * are asked for and made again when the source changes. Nothing else is
 * required from the entity: no interface, no column, no relation.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS)]
class Translatable
{
    /**
     * @param list<string> $fields On the class, the fields it makes translatable
     */
    public function __construct(
        public readonly array $fields = [],
    ) {
    }
}
