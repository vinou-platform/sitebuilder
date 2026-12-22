<?php
namespace Vinou\SiteBuilder\Processors;

use \Vinou\ApiConnector\Api;
use \Vinou\ApiConnector\Tools\Helper;
use \Vinou\ApiConnector\Services\Runtime;
use \Vinou\SiteBuilder\Router\DynamicRoutes;
use \Melbahja\Seo\Sitemap\LinksBuilder;
use \Melbahja\Seo\Sitemap\OutputMode;
use \Monolog\Logger;
use \Monolog\Handler\RotatingFileHandler;

/**
 * Processor for generating sitemaps from the active route configuration.
 *
 * Supports both a structured PHP array representation (renderSitemap) and
 * an XML sitemap response (renderSitemapXML) compliant with the sitemap
 * protocol. Dynamic routes with URL wildcards are expanded by fetching the
 * full item list from the Vinou API.
 *
 * Registered under the key 'sitemap' by default in Site::loadDefaultProcessors().
 */
class Sitemap implements ProcessorInterface {

    /** Most URLs one sitemap file may hold according to the sitemap protocol. */
    private const MAX_URLS = 50000;

    /** @var array<string, mixed> Shared data storage. */
    public array $data = [];

    /** @var array<string, mixed> Processed route listing snapshot. */
    public array $routes = [];

    /** @var DynamicRoutes Route configuration object from the active router. */
    public DynamicRoutes $routeConfig;

    /** @var Api Vinou API instance for fetching dynamic sitemap entries. */
    public Api $api;

    /** @var Logger|null Lazily initialised Monolog logger (development only). */
    private ?Logger $logger = null;

    /**
     * @param DynamicRoutes $routeConfig  Reference to the active router configuration.
     * @param Api           $api          Reference to the active Vinou API instance.
     * @throws \Exception If either dependency is null.
     */
    public function __construct(DynamicRoutes &$routeConfig, Api &$api) {
        $this->api         = $api;
        $this->routeConfig = $routeConfig;
    }

    /**
     * Converts a slash-delimited URL string into a nested associative map.
     *
     * Used internally to build a tree-shaped sitemap array from flat URL paths.
     *
     * @param string               $array      URL segment string (e.g. 'weine/rotwein').
     * @param string               $delimiter  Path separator, typically '/'.
     * @param array<string, mixed> $object     Leaf data to place at the deepest level.
     * @return array<string, mixed>  Nested path map with 'subpages' keys.
     */
    public function arrayToMap(string $array, string $delimiter, array $object): array {
        $split = explode($delimiter, $array, 2);
        if (isset($split[1]))
            return [
                $split[0] => [
                    'subpages' => $this->arrayToMap($split[1], $delimiter, $object)
                ]
            ];
        else
            return [$split[0] => $object];
    }

    /**
     * Builds a structured PHP array of all sitemap-eligible routes.
     *
     * Routes with sitemap set to true generate a single entry. Routes with
     * a sitemap configuration array and a URL wildcard are expanded by
     * calling the specified API function to enumerate all items.
     *
     * @return array<string, mixed>  Nested tree of sitemap entries with 'title' and 'url' keys.
     */
    public function renderSitemap(): array {
        $entries = [];

        foreach ($this->routeConfig->getEnabledConfiguration() as $url => $routeConfig) {
            if (!isset($routeConfig['sitemap']) || $url === '/')
                continue;

            $config = $routeConfig['sitemap'];

            preg_match_all('/{(.+?)}/', $url, $matches);
            if (count($matches[1]) > 0) {
                if (!isset($config['function']))
                    continue;

                $function   = $config['function'];
                $dataKey    = $config['dataKey'] ?? 'data';
                $postData   = $config['params'] ?? [];
                $result     = $this->api->{$function}($postData);

                // API may return false (e.g. a client without products or
                // bundles); skip this route's dynamic entries instead of
                // fatally erroring – same guard as in the XML sitemap.
                if (!is_array($result)) {
                    $this->logSkippedRoute('API returned non-array', [
                        'url'      => $url,
                        'function' => $function,
                        'type'     => gettype($result),
                    ]);
                    continue;
                }

                $data       = $result[$dataKey] ?? $result;
                $titleField = $config['titleField'] ?? 'name';

                $data = $this->fetchPaginatedResults($function, $postData, $result, $data, $dataKey);

                if (!is_array($data) || empty($data))
                    continue;

                foreach ($data as $entry) {
                    foreach ($matches[1] as $fieldName) {
                        if (!isset($entry[$fieldName]))
                            continue;

                        $suburl   = str_replace('{' . $fieldName . '}', $entry[$fieldName], $url);
                        $dataPage = [
                            'title' => $entry[$titleField] ?? false,
                            'url'   => '/' . $suburl
                        ];
                        // replace, not merge: a duplicate slug would otherwise turn
                        // 'title'/'url' into arrays and break the |link filter
                        $entries = array_replace_recursive($entries, $this->arrayToMap($suburl, '/', $dataPage));
                    }
                }
            } else {
                $page    = ['title' => $routeConfig['pageTitle'], 'url' => '/' . $url];
                $entries = array_replace_recursive($entries, $this->arrayToMap($url, '/', $page));
            }
        }

        return $entries;
    }

    /**
     * Renders and outputs a sitemap.xml response directly to the client.
     *
     * Sets the Content-Type header to text/xml, builds a Urlset from all
     * sitemap-eligible routes, and echoes the XML output. Dynamic routes
     * with URL wildcards are expanded via the Vinou API. Product images are
     * included as sitemap image extensions when available.
     *
     * @param array<string, mixed> $routes  The full route configuration array,
     *                                      typically from DynamicRoutes::$configuration.
     */
    public function renderSitemapXML(array $routes): void {
        header('Content-type: text/xml');

        $date = new \DateTime();
        $host = Helper::getCurrentHost();

        // Built in memory and echoed: no file on disk. The stream is passed explicitly because the
        // default of the library is the constant STDOUT, which does not exist outside the command line.
        $builder = new LinksBuilder(
            baseUrl: $host,
            maxUrls: self::MAX_URLS,
            mode: OutputMode::MEMORY,
            options: ['images' => true],
            stream: null,
            hideGenerator: true,
        );
        $count = 0;

        foreach ($routes as $url => $routeConfig) {
            if (!isset($routeConfig['sitemap']))
                continue;

            $url    = ($url === '/') ? '/' : '/' . $url;
            $url    = Helper::getCurrentHost() . $url;
            $config = $routeConfig['sitemap'];

            preg_match_all('/{(.+?)}/', $url, $matches);

            if (count($matches[1]) > 0) {
                if (!isset($config['function'])) {
                    $this->logSkippedRoute('dynamic route without function', ['url' => $url]);
                    continue;
                }

                $function = $config['function'];
                $dataKey  = $config['dataKey'] ?? 'data';
                $postData = $config['params'] ?? [];
                $result   = $this->api->{$function}($postData);

                // API may return false (e.g. empty/failed lookup); skip this
                // route's dynamic entries instead of fatally erroring.
                if (!is_array($result)) {
                    $this->logSkippedRoute('API returned non-array', [
                        'url'      => $url,
                        'function' => $function,
                        'type'     => gettype($result),
                    ]);
                    continue;
                }

                $data     = $result[$dataKey] ?? $result;

                $data = $this->fetchPaginatedResults($function, $postData, $result, $data, $dataKey);

                if (!is_iterable($data)) {
                    $this->logSkippedRoute('resolved data not iterable', [
                        'url'      => $url,
                        'function' => $function,
                        'dataKey'  => $dataKey,
                    ]);
                    continue;
                }

                foreach ($data as $entry) {
                    $createUrl = true;
                    $entryUrl  = $url;

                    foreach ($matches[1] as $fieldName) {
                        if (isset($entry[$fieldName]))
                            $entryUrl = str_replace('{' . $fieldName . '}', $entry[$fieldName], $entryUrl);
                        else
                            $createUrl = false;
                    }

                    if (!$createUrl)
                        continue;

                    if ($count >= self::MAX_URLS) {
                        $this->logSkippedRoute('sitemap limit reached, remaining entries left out', ['url' => $url]);
                        break 2;
                    }

                    $entryDate = isset($entry['chstamp']) ? new \DateTime($entry['chstamp']) : $date;
                    $builder->loc($entryUrl)
                        ->lastMod($entryDate->getTimestamp())
                        ->changeFreq('weekly')
                        ->priority(0.8);

                    if (!empty($entry['image']))
                        $builder->image('https://api.vinou.de' . $entry['image']);

                    $count++;
                }
            } else {
                if ($count >= self::MAX_URLS) {
                    $this->logSkippedRoute('sitemap limit reached, remaining entries left out', ['url' => $url]);
                    break;
                }

                $isHome = ($url === $host . '/');
                $builder->loc($url)
                    ->lastMod($date->getTimestamp())
                    ->changeFreq($isHome ? 'daily' : 'monthly')
                    ->priority($isHome ? 1.0 : 0.6);
                $count++;
            }
        }

        echo $builder->render();
    }

    /**
     * Fetches all pages of a paginated API result and merges them into one array.
     *
     * @param string               $function  API function name to call for subsequent pages.
     * @param array<string, mixed> $postData  Base parameters passed to the API function.
     * @param array<string, mixed> $result    First-page API result, checked for pagination.
     * @param array<mixed>         $data      First-page data array to extend.
     * @param string               $dataKey   Key to extract data from subsequent page results.
     * @return array<mixed>  Complete merged data array across all pages.
     */
    private function fetchPaginatedResults(
        string $function,
        array  $postData,
        array  $result,
        array  $data,
        string $dataKey
    ): array {
        if (!isset($result['pagination']))
            return $data;

        $start = $result['pagination']['current'] + 1;
        $end   = $result['pagination']['total'];

        for ($i = $start; $i <= $end; $i++) {
            $postData['page'] = $i;
            $pageResult       = $this->api->{$function}($postData);
            $page             = $pageResult[$dataKey] ?? $pageResult;
            $data             = array_merge($data, $page);
        }

        return $data;
    }

    /**
     * Logs a skipped sitemap route – only in the local development context.
     *
     * A route can drop out of the XML sitemap for several reasons (dynamic
     * route without a function, API returning a non-array/non-iterable). In
     * production this stays silent; locally it is written via Monolog so the
     * gap is traceable.
     *
     * @param string               $reason Short machine-readable skip reason.
     * @param array<string, mixed> $ctx    Additional context (url, function …).
     */
    private function logSkippedRoute(string $reason, array $ctx = []): void
    {
        $isDev = (defined('VINOU_LOCAL') && VINOU_LOCAL)
              || (defined('VINOU_LOG_LEVEL') && VINOU_LOG_LEVEL === 'DEBUG');

        if (!$isDev)
            return;

        if ($this->logger === null) {
            $logDir = Runtime::logDir();

            $this->logger = new Logger('sitemap');
            $this->logger->pushHandler(new RotatingFileHandler($logDir . 'sitemap.log', 30, Logger::DEBUG));
        }

        $this->logger->warning('Sitemap route skipped: ' . $reason, $ctx);
    }
}
