<?php

declare(strict_types=1);

namespace Componenta\Http\Router\Cache;

use RuntimeException;
use Componenta\Http\Router\Compiler;
use Componenta\Http\Router\CompiledRoutes;
use Componenta\Http\Router\Contract\CompilerInterface;
use Componenta\Http\Router\Contract\GeneratorInterface;
use Componenta\Http\Router\Contract\MatcherInterface;
use Componenta\Http\Router\Contract\RouteCollectorInterface;
use Componenta\Http\Router\Contract\SyntaxParserInterface;
use Componenta\Http\Router\Exception\UnsupportedRouteCacheException;
use Componenta\Http\HttpMethod;
use Componenta\Http\Router\Internal\RouteRegex;
use Componenta\Http\Router\Internal\PreparedMap;
use Componenta\Http\Router\Internal\RouteMatchIndex;
use Componenta\Http\Router\Internal\SourceRouteIndex;
use Componenta\Http\Router\Routes;
use Componenta\Http\Router\Syntax\CompositeSyntax;
use Componenta\Stdlib\Exception\FileWriteCleanupException;
use Componenta\Stdlib\Exception\FileWriteExceptionInterface;
use Componenta\Stdlib\FileWriteOptions;
use Componenta\Stdlib\FileWriter;
use Componenta\VarExport\VarExport;
use Componenta\VarExport\ArrayExporter;
use Componenta\VarExport\EnumExporter;
use Componenta\VarExport\ScalarExporter;

/**
 * Generates optimized route cache.
 *
 * Retains original route syntax and individual expressions. The source and
 * prepared collections execute the same ordered index.
 *
 * @phpstan-import-type RouteData from PreparedMap
 * @phpstan-import-type Payload from PreparedMap
 * @phpstan-import-type IndexData from RouteMatchIndex
 */
final class RouteCacheGenerator
{
    public const int CACHE_VERSION = 23;

    public function __construct(
        public readonly CompilerInterface $compiler = new Compiler(),
    ) {}

    /**
     * Generate cache file from route collection.
     *
     * @param RouteCollectorInterface $routes Routes to cache
     * @param string $cacheFile Target file path
     * @throws RuntimeException If file cannot be written
     */
    public function generate(RouteCollectorInterface $routes, string $cacheFile): void
    {
        $data = $this->compile($routes);
        $this->writeFile($cacheFile, "<?php\n\ndeclare(strict_types=1);\n\nreturn " . (new VarExport(new ScalarExporter(), new ArrayExporter(), new EnumExporter()))->export($data) . ";\n");
    }

    /**
     * Compile routes into cache-ready data structure.
     * @throws UnsupportedRouteCacheException When the source configuration cannot be preserved in a prepared map.
     *
     * Separates static and dynamic routes, chooses optimal storage strategy.
     *
     * @param RouteCollectorInterface $routes Routes to compile
     * @return Payload
     */
    public function compile(RouteCollectorInterface $routes): array
    {
        if (!$this->compiler instanceof Compiler) {
            throw new UnsupportedRouteCacheException('Route compiler cannot be preserved in a cache; use the original route source.');
        }

        // The default runtime delegates matching and generation to collections
        // that implement these contracts. A map of records alone cannot retain
        // behavior supplied by a third-party implementation.
        if (!$routes instanceof Routes && !$routes instanceof CompiledRoutes
            && ($routes instanceof MatcherInterface || $routes instanceof GeneratorInterface)) {
            throw new UnsupportedRouteCacheException('Custom route collection matching or generation cannot be preserved in a cache; use the original route source.');
        }

        $explicitSyntax = ($routes instanceof Routes || $routes instanceof CompiledRoutes) ? $routes->syntax : null;
        $syntax = $explicitSyntax ?? $this->compiler->syntax;
        foreach (['generation' => $syntax, 'compiler' => $this->compiler->syntax] as $role => $parser) {
            if (!in_array($parser::class, PreparedMap::SYNTAXES, true)
                || ($parser instanceof CompositeSyntax && $parser != new CompositeSyntax())) {
                throw new UnsupportedRouteCacheException(sprintf('Route %s syntax cannot be preserved in a cache; use the original route source.', $role));
            }
        }

        // Compare only after rejecting unsupported syntax. Distinct custom parsers
        // may contain recursive object graphs that PHP cannot compare by value.
        if (($routes instanceof Routes || $routes instanceof CompiledRoutes) && $routes->compiler != $this->compiler) {
            throw new UnsupportedRouteCacheException('Route cache must use the source collection compiler.');
        }

        $routeData = [];
        $defaultTokens = $this->compiler->compile('/')->tokens;

        // Snapshot effective records once. Source and prepared paths share
        // the same compiler validation and conflict semantics.
        $records = iterator_to_array($routes, false);
        $index = new SourceRouteIndex($records, $this->compiler);
        foreach ($records as $route) {
            $compiled = $index->pattern($route->name);

            $data = [
                'path' => $route->path,
                'handler' => $route->handler->value,
            ];
            $record = [];
            if ($route->tokens !== []) { $record['tokens'] = $route->tokens; }
            if ($route->defaults !== []) { $record['defaults'] = $route->defaults; }
            if ($record !== []) { $data['record'] = $record; }

            $parameterNames = $compiled->parameterNames();
            $tokens = array_diff_assoc($compiled->tokens, $defaultTokens);
            if ($route->methods !== [HttpMethod::GET]) { $data['methods'] = $route->methods; }
            if ($route->middlewares !== null) { $data['middlewares'] = $route->middlewares->toArray(); }
            if ($tokens !== []) { $data['tokens'] = $tokens; }
            if ($compiled->defaults !== []) { $data['defaults'] = $compiled->defaults; }
            if ($parameterNames !== []) { $data['paramNames'] = $parameterNames; }
            if ($compiled->hasParameters()) { $data['regex'] = RouteRegex::anchored($compiled->regex); }
            if ($compiled->optionalParameters !== []) { $data['optionalParams'] = $compiled->optionalParameters; }
            if ($route->group !== null) { $data['group'] = $route->group; }
            $routeData[$route->name] = $data;
        }

        return $this->compactCache(
            $index->export(),
            $routeData,
            $defaultTokens,
            $syntax::class,
            $this->compiler->syntax::class,
            $explicitSyntax !== null,
        );
    }

    /**
     * @param IndexData $index
     * @param array<array-key, RouteData> $routeData
     * @param array<string, string> $defaultTokens
     * @param class-string<SyntaxParserInterface> $generationSyntax
     * @param class-string<SyntaxParserInterface> $compilerSyntax
     * @return Payload
     */
    private function compactCache(
        array $index,
        array $routeData,
        array $defaultTokens,
        string $generationSyntax,
        string $compilerSyntax,
        bool $explicitGenerationSyntax,
    ): array {
        $cache = ['version' => self::CACHE_VERSION];
        if ($index['staticRoutes'] !== []) { $cache['staticRoutes'] = $index['staticRoutes']; }
        if ($index['dynamicIndex'] !== []) { $cache['dynamicIndex'] = $index['dynamicIndex']; }
        if ($index['methodAliases'] !== []) { $cache['methodAliases'] = $index['methodAliases']; }
        if ($routeData !== []) { $cache['routeData'] = $routeData; }
        if ($explicitGenerationSyntax) {
            $cache['explicitGenerationSyntax'] = true;
        }

        if ($compilerSyntax !== CompositeSyntax::class) {
            $cache['compilerSyntax'] = $compilerSyntax;
        }

        if ($generationSyntax !== CompositeSyntax::class) {
            $cache['generationSyntax'] = $generationSyntax;
        }

        if ($defaultTokens !== CompilerInterface::DEFAULT_PATTERNS) {
            $cache['defaultTokens'] = $defaultTokens;
        }

        $fingerprint = PreparedMap::fingerprint($cache);
        if ($fingerprint === null) {
            throw new UnsupportedRouteCacheException('Route cache cannot preserve referenced array slots; use the original route source.');
        }
        $cache['fingerprint'] = $fingerprint;
        return $cache;
    }

    /**
     * Atomically write content to file.
     *
     * Uses temp file + rename for atomic write. Invalidates OPcache if available.
     *
     * @param string $filename Target file path
     * @param string $content File content
     * @throws RuntimeException If directory creation or file write fails
     */
    private function writeFile(string $filename, string $content): void
    {
        if (preg_match('~\A[a-z0-9+.-]+://~i', $filename) === 1 || str_contains($filename, "\0")) {
            $this->writeWithStreamWrapper($filename, $content);
        } else {
            try {
                FileWriter::replaceAtomic(
                    $filename,
                    $content,
                    new FileWriteOptions(directoryPermissions: 0o755),
                    createdPermissionsMask: 0o755,
                );
            } catch (FileWriteExceptionInterface $failure) {
                $primary = $failure instanceof FileWriteCleanupException ? $failure->writeFailure : $failure;
                $cause = $primary;
                while ($cause !== null && !$cause instanceof \ErrorException) {
                    $cause = $cause->getPrevious();
                }
                throw new RuntimeException("Failed to write route cache: $filename", previous: $cause ?? $primary);
            }
        }

        if (function_exists('opcache_invalidate')) {
            set_error_handler(static fn (): bool => true, E_WARNING);
            try {
                opcache_invalidate($filename, true);
            } finally {
                restore_error_handler();
            }
        }
    }

    private function writeWithStreamWrapper(string $filename, string $content): void
    {
        $directory = dirname($filename);
        $tempFile = null;
        $stream = null;

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING);
        try {
            $this->ensureDirectory($directory);

            $candidate = $filename . '.tmp.' . bin2hex(random_bytes(16));
            $stream = fopen($candidate, 'xb');
            if ($stream === false) {
                throw new RuntimeException("Failed to create temporary file: $candidate");
            }
            // Only clean up a path after successfully creating it exclusively.
            $tempFile = $candidate;

            if (DIRECTORY_SEPARATOR === '/') {
                $stat = fstat($stream);
                if ($stat === false || !chmod($tempFile, ($stat['mode'] & 0o777) & ~0o022)) {
                    throw new RuntimeException("Failed to secure temporary file: $tempFile");
                }
            }
            if (fwrite($stream, $content) !== strlen($content) || !fflush($stream)) {
                throw new RuntimeException("Failed to write complete file: $tempFile");
            }
            if (!fclose($stream)) {
                throw new RuntimeException("Failed to close temporary file: $tempFile");
            }
            $stream = null;
            if (!rename($tempFile, $filename)) {
                throw new RuntimeException("Failed to publish route cache: $filename");
            }
            $tempFile = null;
        } catch (\ErrorException|\ValueError $error) {
            throw new RuntimeException("Failed to write route cache: $filename", previous: $error);
        } finally {
            try {
                // Cleanup is needed only after a failure. Do not hide the
                // original exception if closing or unlinking also fails.
                try {
                    if (is_resource($stream)) { fclose($stream); }
                } catch (\Throwable) {}
                try {
                    if ($tempFile !== null && is_file($tempFile)) { unlink($tempFile); }
                } catch (\Throwable) {}
            } finally {
                restore_error_handler();
            }
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) { return; }

        try {
            if (mkdir($directory, 0755, true)) { return; }
        } catch (\ErrorException $error) {
            clearstatcache(true, $directory);
            if (is_dir($directory)) { return; }
            throw new RuntimeException("Failed to create directory: $directory", previous: $error);
        }
        clearstatcache(true, $directory);
        if (!is_dir($directory)) {
            throw new RuntimeException("Failed to create directory: $directory");
        }
    }
}
