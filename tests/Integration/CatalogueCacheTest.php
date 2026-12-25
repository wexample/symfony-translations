<?php

namespace Wexample\SymfonyTranslations\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Wexample\SymfonyTranslations\Tests\Fixtures\App\AppKernel;

/**
 * The resolved catalogue of a locale is read from the kernel cache while
 * none of its files changes, and resolved again once one does — in debug.
 * Out of debug the cache is trusted until a deployment clears it.
 */
class CatalogueCacheTest extends KernelTestCase
{
    private const string MESSAGES = __DIR__ . '/../Fixtures/App/translations/test/messages.fr.yml';

    protected static function getKernelClass(): string
    {
        return AppKernel::class;
    }

    public function testTheResolvedCatalogueIsKeptUntilAFileChanges(): void
    {
        $this->assertSame('Bonjour', $this->render());

        $cacheFile = self::$kernel->getCacheDir() . '/wexample_translations/catalogues/fr.php';
        $this->assertFileExists($cacheFile);

        // Nothing changed: the cached catalogue answers, even a doctored one.
        $cached = include $cacheFile;
        $cached['content']['translations.test.messages']['hello'] = 'Bonjour du cache';
        file_put_contents($cacheFile, '<?php return ' . var_export($cached, true) . ';');
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($cacheFile, true);
        }
        $this->assertSame('Bonjour du cache', $this->render());

        // A file touched: resolved again from the files.
        clearstatcache();
        touch(self::MESSAGES, filemtime(self::MESSAGES) + 1);
        $this->assertSame('Bonjour', $this->render());
    }

    public function testOutOfDebugTheCacheIsTrustedWithoutLookingAtTheFiles(): void
    {
        $this->assertSame('Bonjour', $this->render(debug: false));
        $cacheFile = self::$kernel->getCacheDir() . '/wexample_translations/catalogues/fr.php';

        $cached = include $cacheFile;
        $cached['content']['translations.test.messages']['hello'] = 'Bonjour du cache';
        file_put_contents($cacheFile, '<?php return ' . var_export($cached, true) . ';');
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($cacheFile, true);
        }

        clearstatcache();
        touch(self::MESSAGES, filemtime(self::MESSAGES) + 1);
        $this->assertSame('Bonjour du cache', $this->render(debug: false));

        unlink($cacheFile);
        $this->assertSame('Bonjour', $this->render(debug: false));
    }

    public function testTheCacheIsWritableOnlyByWhomTheSystemLets(): void
    {
        $this->render();
        $cacheFile = self::$kernel->getCacheDir() . '/wexample_translations/catalogues/fr.php';

        // Written again where the system keeps group and others from
        // writing: the file is php, included by the next request.
        unlink($cacheFile);
        $previous = umask(0022);

        try {
            $this->render();
        } finally {
            umask($previous);
        }

        clearstatcache();
        $this->assertSame('644', decoct(fileperms($cacheFile) & 0777));
    }

    private function render(bool $debug = true): string
    {
        self::ensureKernelShutdown();
        self::bootKernel(['debug' => $debug]);

        return trim(self::getContainer()->get(Environment::class)->render('page.html.twig'));
    }
}
