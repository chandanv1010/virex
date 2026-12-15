<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds public/sitemap.xml from the routers table.
 * nginx serves *.xml as static files (it never reaches Laravel), so the
 * sitemap must exist on disk; cron runs this command periodically.
 */
class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate';

    protected $description = 'Generate public/sitemap.xml from published products, posts and catalogues';

    /** routers.controllers class basename => [table, priority, changefreq] */
    private array $modules = [
        'ProductCatalogueController' => ['product_catalogues', '0.8', 'weekly'],
        'PostCatalogueController'    => ['post_catalogues', '0.8', 'weekly'],
        'ProductController'          => ['products', '0.6', 'monthly'],
        'PostController'             => ['posts', '0.6', 'monthly'],
    ];

    /** Routers that 404 on the frontend although their record is published. */
    private array $exclude = ['ve-chung-toi'];

    public function handle(): int
    {
        $base = rtrim(config('app.url'), '/') . '/';
        $suffix = config('apps.general.suffix', '.html');
        $languageId = DB::table('languages')->where('current', 1)->value('id') ?? 1;

        $urls = [
            ['loc' => $base, 'lastmod' => now()->toDateString(), 'priority' => '1.0', 'changefreq' => 'daily'],
            ['loc' => $base . 'lien-he' . $suffix, 'lastmod' => null, 'priority' => '0.5', 'changefreq' => 'yearly'],
        ];

        foreach ($this->modules as $controller => [$table, $priority, $freq]) {
            $rows = DB::table('routers as r')
                ->join($table . ' as m', 'm.id', '=', 'r.module_id')
                ->where('r.controllers', 'App\\Http\\Controllers\\Frontend\\' . $controller)
                ->where('r.language_id', $languageId)
                ->where('m.publish', 2)
                ->whereNull('m.deleted_at')
                ->whereNotIn('r.canonical', $this->exclude)
                ->orderBy('m.id')
                ->get(['r.canonical', 'm.updated_at', 'm.created_at']);

            foreach ($rows as $row) {
                $date = $row->updated_at ?? $row->created_at;
                $urls[] = [
                    'loc' => $base . $row->canonical . $suffix,
                    'lastmod' => $date ? substr($date, 0, 10) : null,
                    'priority' => $priority,
                    'changefreq' => $freq,
                ];
            }
        }

        // Standalone pages that have a router but no publish flag (e.g. kiem-dinh-chat-luong).
        $pages = DB::table('routers')
            ->where('controllers', 'App\\Http\\Controllers\\Frontend\\QualityInspectionController')
            ->where('language_id', $languageId)
            ->pluck('canonical');
        foreach ($pages as $canonical) {
            $urls[] = ['loc' => $base . $canonical . $suffix, 'lastmod' => null, 'priority' => '0.8', 'changefreq' => 'monthly'];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $u) {
            $xml .= '  <url><loc>' . htmlspecialchars($u['loc'], ENT_XML1) . '</loc>'
                . ($u['lastmod'] ? '<lastmod>' . $u['lastmod'] . '</lastmod>' : '')
                . '<changefreq>' . $u['changefreq'] . '</changefreq>'
                . '<priority>' . $u['priority'] . '</priority></url>' . "\n";
        }
        $xml .= '</urlset>' . "\n";

        // Write atomically so a crawler never sees a half-written file.
        $target = public_path('sitemap.xml');
        $tmp = $target . '.tmp';
        file_put_contents($tmp, $xml);
        rename($tmp, $target);

        $this->info(count($urls) . ' URLs written to ' . $target);
        return self::SUCCESS;
    }
}
