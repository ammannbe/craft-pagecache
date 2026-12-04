<?php

/**
 * Page Cache plugin for Craft CMS
 *
 * Simple HTML Page Cache Plugin
 *
 * @link      https://github.com/ammannbe
 * @copyright Copyright (c) 2022 Benjamin Ammann
 */

namespace suhype\pagecache\services;

use Craft;
use craft\base\Element;
use craft\elements\Entry;
use GuzzleHttp\Pool;
use suhype\pagecache\PageCache;
use suhype\pagecache\records\PageCacheRecord;

/**
 * @author    Benjamin Ammann
 * @package   PageCache
 * @since     0.0.1
 */
class CreateCacheService extends PageCacheService
{
    private function getFooter(): string
    {
        return '<!-- Cached by Page Cache at ' . gmdate('Y-m-d\TH:i:s\Z') . ' -->';
    }

    /**
     * Write to a temporary file first, so a rewrite rule never serves a half written file
     */
    private function writeFile(string $path, string $contents): bool
    {
        $tmpPath = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmpPath, $contents) !== false && @rename($tmpPath, $path)) {
            return true;
        }

        @unlink($tmpPath);

        Craft::error(
            Craft::t('pagecache', 'Page Cache could not be written to "{path}"', ['path' => $path]),
            __METHOD__
        );

        return false;
    }

    private function createPageCacheFile(Element $element, ?string $query, string $html): bool
    {
        $path = $this->parsePath($element, $query);

        if ($path === null) {
            return false;
        }

        $html .= $this->getFooter();

        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            Craft::error(
                Craft::t('pagecache', 'Page Cache could not be written to "{path}"', ['path' => $path]),
                __METHOD__
            );

            return false;
        }

        if (!$this->writeFile($path, $html)) {
            return false;
        }

        if ($this->gzip) {
            $this->writeFile("{$path}.gz", gzencode($html, 6));
        }

        if ($this->brotli) {
            $this->writeFile("{$path}.br", brotli_compress($html));
        }

        return true;
    }

    /**
     * Generate the cache of all pages (warm up), existing caches stay until they are replaced
     */
    public function create($siteId = null, bool $queue = true): ?bool
    {
        $rows = Entry::find()
            ->siteId($siteId ?? '*')
            ->uri(':notempty:')
            ->select(['elements.id', 'elements_sites.siteId', 'elements_sites.uri'])
            ->asArray()
            ->all();

        $pages = [];
        foreach ($rows as $row) {
            $url = '/' . trim(str_replace(Element::HOMEPAGE_URI, '', (string) $row['uri']), '/');
            $pages["{$row['siteId']}:{$url}"] = [
                'siteId' => (int) $row['siteId'],
                'url' => $url,
                'elementId' => (int) $row['id'],
                'delete' => false,
            ];
        }

        $this->queuePages($pages);

        return true;
    }

    /**
     * Generate the cache of the given absolute URLs right away (no queue), e.g. the most important pages
     * after a deploy. The site request writes the cache file, existing caches are replaced.
     *
     * @param string[] $urls absolute URLs of the sites
     * @return array{generated: string[], failed: string[], skipped: string[]}
     */
    public function generateUrls(array $urls): array
    {
        $result = ['generated' => [], 'failed' => [], 'skipped' => []];
        $requests = [];

        foreach (array_unique(array_filter(array_map('trim', $urls), 'strlen')) as $url) {
            $generateUrl = $this->resolveGenerateUrl($url);
            if ($generateUrl === null) {
                $result['skipped'][] = $url;
                continue;
            }

            $requests[$url] = $generateUrl;
        }

        if (empty($requests)) {
            return $result;
        }

        $client = $this->createGenerateClient();
        $headers = $this->getGenerateHeaders();
        $keys = array_keys($requests);
        $generators = function () use ($client, $requests, $headers) {
            foreach ($requests as $generateUrl) {
                yield fn() => $client->getAsync($generateUrl, ['headers' => $headers]);
            }
        };

        $pool = new Pool($client, $generators(), [
            'concurrency' => max(1, PageCache::$plugin->settings->generateConcurrency),
            'fulfilled' => function ($response, $index) use ($keys, &$result) {
                $result['generated'][] = $keys[$index];
            },
            'rejected' => function ($reason, $index) use ($keys, &$result) {
                $message = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                Craft::warning("Page Cache could not generate \"{$keys[$index]}\": {$message}", 'pagecache');
                $result['failed'][] = $keys[$index];
            },
        ]);

        $pool->promise()->wait();

        return $result;
    }

    /**
     * Generate URL for an absolute URL of one of the sites, null if no site matches
     */
    private function resolveGenerateUrl(string $url): ?string
    {
        $matchedSite = null;
        $matchedBase = '';

        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $base = rtrim((string) $site->getBaseUrl(), '/');
            if ($base === '' || !str_starts_with($url, $base) || strlen($base) <= strlen($matchedBase)) {
                continue;
            }

            // "https://x.ch" must not match "https://x.ch.evil.com"
            $rest = substr($url, strlen($base));
            if ($rest !== '' && !in_array($rest[0], ['/', '?'], true)) {
                continue;
            }

            $matchedSite = $site;
            $matchedBase = $base;
        }

        if (!$matchedSite) {
            return null;
        }

        return $this->getGenerateUrl($matchedSite, substr($url, strlen($matchedBase)));
    }

    public function createFromSiteRequest(Element $element, ?string $query, string $html): bool
    {
        if (!$this->shouldCache($element, $query, $html)) {
            // Only touch the file system and database if there is something to remove
            // (e.g. the page got excluded), not on every request of an uncached page
            if ($this->pageCacheFileExists($element, $query)) {
                PageCache::$plugin->deleteCacheService->deleteForElement($element, $query);
            }

            return false;
        }

        if (!$this->createPageCacheFile($element, $query, $html)) {
            return false;
        }

        $condition = [
            'url'    => $this->parseUrl($element, $query),
            'siteId' => $element->getSite()->id,
        ];

        $pageCacheRecord = PageCacheRecord::findOne($condition) ?? new PageCacheRecord($condition);
        $pageCacheRecord->elementId = $element->id;
        $pageCacheRecord->tags = $this->parsePageCacheMetaTag('tags', $html);

        if (!$pageCacheRecord->save()) {
            return false;
        }

        PageCache::$plugin->trackingService->save((int) $pageCacheRecord->id);

        return true;
    }
}
