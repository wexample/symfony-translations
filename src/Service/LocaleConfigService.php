<?php

namespace Wexample\SymfonyTranslations\Service;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Adds a locale to framework.enabled_locales in the application's translation
 * config, the list LocaleService and the router read.
 *
 * The file is edited line by line rather than dumped again, so its comments
 * and its layout survive.
 */
class LocaleConfigService
{
    final public const string CONFIG_FILE = 'config/packages/translation.yaml';

    public function __construct(
        private readonly string $projectDir,
        private readonly LocaleService $localeService,
    ) {
    }

    /**
     * @return bool False when the locale was already enabled
     */
    public function enableLocale(string $locale): bool
    {
        $path = $this->projectDir.'/'.self::CONFIG_FILE;

        if (! is_file($path)) {
            throw new \RuntimeException('No translation config to enable the locale in: '.$path);
        }

        // Read from the file, not the container: a run enabling several locales
        // would otherwise start each time from the list it was compiled with.
        $locales = array_values(array_unique([
            $this->localeService->getDefaultLocale(),
            ...(Yaml::parseFile($path)['framework']['enabled_locales'] ?? []),
        ]));

        if (in_array($locale, $locales, true)) {
            return false;
        }

        $line = '    enabled_locales: '.Yaml::dump([...$locales, $locale], 0);
        $content = file_get_contents($path);

        if (preg_match('/^    enabled_locales:.*$/m', $content)) {
            $content = preg_replace('/^    enabled_locales:.*$/m', $line, $content, 1);
        } elseif (preg_match('/^    default_locale:.*$/m', $content)) {
            $content = preg_replace('/^(    default_locale:.*)$/m', "$1\n".$line, $content, 1);
        } else {
            $content = preg_replace('/^framework:\s*$/m', "framework:\n".$line, $content, 1);
        }

        // Read again before it is written: the lines above expect the layout
        // of the recipe. A list written as a block, another indentation, no
        // `framework:` line of its own come out invalid, or unchanged — a
        // file the application would no longer build with, or a locale said
        // added that is not.
        try {
            $written = Yaml::parse($content)['framework']['enabled_locales'] ?? null;
        } catch (ParseException) {
            $written = null;
        }

        if (! is_array($written) || ! in_array($locale, $written, true)) {
            throw new \RuntimeException(sprintf(
                '"%s" could not be added to framework.enabled_locales in %s, which is not laid out as this edit expects. Write it there by hand: %s',
                $locale,
                $path,
                trim($line)
            ));
        }

        file_put_contents($path, $content);

        return true;
    }
}
