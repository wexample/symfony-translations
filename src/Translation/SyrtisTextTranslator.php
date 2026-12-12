<?php

namespace Wexample\SymfonyTranslations\Translation;

use SyrtisClient\Common\SyrtisClient;
use SyrtisClient\Entity\Message;
use SyrtisClient\Entity\Session;
use SyrtisClient\Repository\SessionRepository;
use Wexample\SymfonyTranslations\Exception\TranslationReplyException;
use Wexample\SymfonyTranslations\Interface\TextTranslatorInterface;

/**
 * Translates through a session on a Syrtis translation scenario, a batch of
 * texts per request. The scenario receives, stamped `translate`:
 *
 * - a `LANG_CONFIG` message of the content type `language/pair`,
 *   `{"source": {"code": "fr", "name": "French"}, "target": {"code": "en-GB",
 *   "name": "English (United Kingdom)"}}`: each language's tag as the norm
 *   writes it (BCP 47, its parts joined by hyphens: Symfony's `en_GB` is
 *   `en-GB`), and its English name from the ICU data — what a prompt says to
 *   the model, with no table of languages to keep there;
 * - a `content/json` message holding the batch, a JSON object of texts by key.
 *
 * It answers with a conversation message or a `content/json` one, holding a JSON object of the
 * translations under the same keys, leaving `[#n]` placeholders untouched.
 * A text already written in the target language comes back as `__SAME__`
 * ("Salut" asked in French): the whole reply for the batch, or the value of
 * one of its keys. The source text is then kept as its translation.
 * Batches are cut to fit `max_batch_length` characters of texts, so that the
 * model's answer stays within its output.
 *
 * A model now and then skips a key of a long batch, answers plain text, or
 * breaks its JSON with a quote it leaves unescaped (Hebrew `דו"ח`). The keys
 * left out are asked once more, together, then each on its own, so that one
 * broken text no longer takes its batch with it; those still missing are left
 * out of the result, for the caller to ask again later. A single text answered
 * as plain text is taken as its translation, and its object read past such a
 * quote; a broken object is never taken for plain text.
 */
class SyrtisTextTranslator implements TextTranslatorInterface
{
    final public const string ENGINE_NAME = 'syrtis';

    final public const string MESSAGE_NAME_LANG_CONFIG = 'LANG_CONFIG';

    /** The content type of the `LANG_CONFIG` message: the language translated from, and the one into. */
    final public const string CONTENT_TYPE_LANGUAGE_PAIR = 'language/pair';

    final public const string STAMP_TRANSLATE = 'translate';

    final public const string REPLY_SAME = '__SAME__';

    /** What the scenario answers in: a conversation message, or the JSON object as such. */
    private const array REPLY_CONTENT_TYPES = [Message::CONTENT_TYPE_CONVERSATION_MESSAGE, Message::CONTENT_TYPE_JSON];

    public function __construct(
        private readonly SyrtisClient $client,
        private readonly string $sessionSecureId,
        private readonly int $maxBatchLength,
    ) {
    }

    public function translate(
        array $texts,
        string $sourceLocale,
        string $targetLocale
    ): array {
        $translations = [];

        foreach ($this->buildBatches($texts) as $batch) {
            foreach ($this->translateBatch($batch, $sourceLocale, $targetLocale) as $key => $translation) {
                $translations[$key] = $translation;
            }
        }

        return $translations;
    }

    public function getEngineName(): string
    {
        return self::ENGINE_NAME;
    }

    /**
     * @param array<array-key, string> $texts
     * @return array<array-key, string>[] A text longer than the limit makes a batch of its own.
     */
    private function buildBatches(array $texts): array
    {
        $batches = [];
        $batch = [];
        $length = 0;

        foreach ($texts as $key => $text) {
            $textLength = mb_strlen($text);

            if ([] !== $batch && $length + $textLength > $this->maxBatchLength) {
                $batches[] = $batch;
                $batch = [];
                $length = 0;
            }

            $batch[$key] = $text;
            $length += $textLength;
        }

        if ([] !== $batch) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * @param array<array-key, string> $batch
     * @return array<array-key, string> Without the keys left out each time
     */
    private function translateBatch(
        array $batch,
        string $sourceLocale,
        string $targetLocale
    ): array {
        $translations = $this->requestTranslations($batch, $sourceLocale, $targetLocale);
        $missing = array_diff_key($batch, $translations);

        if ([] !== $missing) {
            $translations += $this->requestTranslations($missing, $sourceLocale, $targetLocale);
            $missing = array_diff_key($batch, $translations);
        }

        // Asked together twice already: what fails now is the text itself.
        if (count($missing) > 1) {
            foreach ($missing as $key => $text) {
                $translations += $this->requestTranslations([$key => $text], $sourceLocale, $targetLocale);
            }
        }

        return $translations;
    }

    /**
     * @param array<array-key, string> $batch
     * @return array<array-key, string> The keys of $batch the reply holds
     */
    private function requestTranslations(
        array $batch,
        string $sourceLocale,
        string $targetLocale
    ): array {
        /** @var SessionRepository $sessions */
        $sessions = $this->client->getRepository(Session::class);

        $messages = $sessions->sendMessage(
            $this->sessionSecureId,
            messages: [
                [
                    'content' => json_encode([
                        'source' => self::languageOf($sourceLocale),
                        'target' => self::languageOf($targetLocale),
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'contentType' => self::CONTENT_TYPE_LANGUAGE_PAIR,
                    'name' => self::MESSAGE_NAME_LANG_CONFIG,
                    'stamps' => [self::STAMP_TRANSLATE],
                ],
                [
                    // Keys as strings, so that a list is sent as an object too.
                    'content' => json_encode((object) $batch, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'contentType' => Message::CONTENT_TYPE_JSON,
                    'stamps' => [self::STAMP_TRANSLATE],
                ],
            ],
            sync: true,
        );

        $content = trim((string) $this->findReply($messages)->getContent());

        if (self::REPLY_SAME === $content) {
            return $batch;
        }

        $decoded = json_decode($content, true);

        if (! is_array($decoded)) {
            // Of several texts, nothing can be told apart: all are left out,
            // to be asked again.
            return 1 === count($batch) ? $this->readSingleReply($batch, $content) : [];
        }

        $translations = [];
        foreach (array_keys($batch) as $key) {
            if (! array_key_exists((string) $key, $decoded)) {
                continue;
            }

            $translation = (string) $decoded[(string) $key];
            $translations[$key] = self::REPLY_SAME === trim($translation) ? $batch[$key] : $translation;
        }

        return $translations;
    }

    /**
     * A model asked for one text now and then answers the translated text
     * alone, without its JSON wrapper, or wraps it in an object its own quotes
     * break. Such an object is read up to its last quote; one that cannot be
     * read is left out, never written as a translation.
     *
     * @param array<array-key, string> $batch The one text
     * @return array<array-key, string>
     */
    private function readSingleReply(
        array $batch,
        string $content
    ): array {
        $key = array_key_first($batch);

        if (! str_starts_with($content, '{')) {
            return [$key => $content];
        }

        $pattern = '/^\{\s*"'.preg_quote((string) $key, '/').'"\s*:\s*"(.*)"\s*\}$/su';
        if (! preg_match($pattern, $content, $match)) {
            return [];
        }

        $translation = json_decode('"'.preg_replace('/(?<!\\\\)"/', '\\"', $match[1]).'"');

        if (! is_string($translation)) {
            return [];
        }

        return [$key => self::REPLY_SAME === trim($translation) ? $batch[$key] : $translation];
    }

    /**
     * @param Message[] $messages
     */
    private function findReply(array $messages): Message
    {
        // What the scenario could not do says so: never taken for a
        // translation, whatever it answered besides.
        foreach ($messages as $message) {
            if (Message::CONTENT_TYPE_ERROR === $message->getContentType()) {
                throw new TranslationReplyException('The translation scenario failed: '.self::errorOf($message));
            }
        }

        foreach ($messages as $message) {
            if (Message::ORIGIN_NODE === $message->getOrigin() && in_array($message->getContentType(), self::REPLY_CONTENT_TYPES, true)) {
                return $message;
            }
        }

        throw new TranslationReplyException('The translation scenario gave no reply.');
    }

    /** What an error message of the scenario says, in a line. */
    private static function errorOf(Message $message): string
    {
        $content = (string) $message->getContent();
        $decoded = json_decode($content, true);

        return mb_substr(is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : $content, 0, 300);
    }

    /**
     * A language of the pair: its BCP 47 tag — a Symfony locale's parts
     * joined by hyphens rather than underscores, `pt_BR` as `pt-BR` —, and
     * its name in English.
     *
     * @return array{code: string, name: string}
     */
    private static function languageOf(string $locale): array
    {
        return ['code' => str_replace('_', '-', $locale), 'name' => \Locale::getDisplayName($locale, 'en')];
    }
}
