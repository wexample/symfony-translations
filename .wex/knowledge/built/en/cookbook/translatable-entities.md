## Translatable entities

Content is written in the default locale and read in every other one. The entity keeps its source text; the other languages live in the `content_translation` table, one row per entity, field and language.

### Mark the fields

```php
use Wexample\SymfonyTranslations\Attribute\Translatable;

#[ORM\Entity]
class Article extends AbstractEntity
{
    #[ORM\Column(type: Types::STRING, length: 128)]
    protected string $slug;

    #[Translatable]
    #[ORM\Column(type: Types::STRING, length: 255)]
    protected string $title;

    #[Translatable]
    #[ORM\Column(type: Types::TEXT)]
    protected string $summary;
}
```

Nothing else is asked of the entity: no interface, no column, no relation. A slug is not marked: it has a way of its own (below). The table itself comes with the bundle's own mapping — generate and run a migration once:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

A field the entity holds from a parent or a trait of another package — which it cannot mark where it is declared — is named on the class:

```php
#[Translatable(fields: ['title', 'body'])]
class Article extends AbstractWritingEntity
{
}
```

### Read them

In a template, `translated()` wraps the entity, or a list of them:

```twig
{% set article = translated(article) %}
<h1>{{ article.title }}</h1>
<p>{{ article.summary }}</p>
<a href="{{ path('article_show', { slug: article.slug }) }}">…</a>
```

The marked fields come in the current language, anything else is read from the entity. The wrapper is read-only: the entity it holds is never changed, so saving it never writes a translation over the source. `translated(article, 'de')` reads another language than the current one.

An entity serialized for the api carries its marked fields in the language of the request: api urls have none, so it comes from the `_locale` cookie or the `Accept-Language` header.

In PHP, the same through `ContentTranslationService`:

```php
$title = $contentTranslationService->translateField($article, 'title');
$fields = $contentTranslationService->translateEntity($article, 'fr'); // ['title' => …, 'summary' => …]
```

### When translations are made

A field is translated the first time it is read in a language — synchronously, every missing field of the entity in one call to the engine — then stored. It is made again when its source changes: each row keeps the hash of the source it was made from.

To translate ahead of the readers:

```bash
php bin/console translations:translate-content fr es de                  # every class with #[Translatable] fields, into each locale
php bin/console translations:translate-content fr --entity='App\Entity\Article'   # one class
php bin/console translations:translate-content fr --force                # redo what an engine made
```

### Not before it is ready

A draft is not worth an engine's work: implement `TranslationReadinessInterface` and say when it is.

```php
use Wexample\SymfonyTranslations\Interface\TranslationReadinessInterface;

class Article extends AbstractEntity implements TranslationReadinessInterface
{
    public function isReadyForTranslation(): bool
    {
        return $this->published;
    }
}
```

While it is not, nothing is sent to the engine — by a page, the api or `translations:translate-content`. Read in another language, it shows the wording written by hand and what was already translated and still holds, its own words for the rest. The first read once it is ready translates what is missing.

### Wording written by hand

```php
$contentTranslationService->setManualTranslation($article, 'title', 'fr', 'Bienvenue');
```

A row written by hand has no engine: neither a change of source nor `--force` replaces it.

### A slug per language

An address reads best in the reader's language: `/de/articles/steuern-oder-erleiden` rather than the French slug. Name the slug and the field it is made from on the class:

```php
use Wexample\SymfonyTranslations\Attribute\TranslatableSlug;

#[Translatable(fields: ['title'])]
#[TranslatableSlug(field: 'slug', from: 'title')]
class Article extends AbstractEntity
{
}
```

In a language, the slug is made from the translated title the first time it is asked for, free among the slugs of its kind in that language, stored with the translations — and kept: a title translated again does not move an address already shared. Until the title is translated — a draft not ready, an engine failing, a title that reads the same —, the entity's own slug serves and nothing is stored. A slug written by hand (`setManualTranslation($article, 'slug', 'de', …)`) is kept the same.

In a template, `translated(article).slug` is the slug in the current language:

```twig
<a href="{{ path('article_show', { slug: translated(article).slug }) }}">…</a>
```

A page finds its entity through `SlugTranslationService::findBySlug()`: by its slug in the language of the request, then by its own slug, then by its slug in any other language — an address written before the title was translated, or in another language, still leads somewhere. The page sends it on to its slug in that language when they differ:

```php
$article = $slugTranslationService->findBySlug(Article::class, $slug);

if (null !== $article && $slug !== $canonical = $slugTranslationService->translateSlug($article)) {
    return $this->redirectToRoute('article_show', ['slug' => $canonical], 301);
}
```
