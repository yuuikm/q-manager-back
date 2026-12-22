<?php

namespace App\Console\Commands;

use App\Services\ImageOptimizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class OptimizeImages extends Command
{
    protected $signature = 'images:optimize {--dir=* : Directories on the public disk} {--dry-run : Only report sizes}';

    protected $description = 'Resize and recompress already uploaded images in place, keeping their paths';

    private const DEFAULT_DIRS = ['sliders', 'news/images', 'news/featured', 'courses/images'];

    public function handle(ImageOptimizer $optimizer): int
    {
        $disk = Storage::disk('public');
        $dirs = $this->option('dir') ?: self::DEFAULT_DIRS;
        $saved = 0;
        $count = 0;

        foreach ($dirs as $dir) {
            foreach ($disk->allFiles($dir) as $path) {
                if (!preg_match('/\.(jpe?g|png|webp)$/i', $path)) {
                    continue;
                }

                if ($this->option('dry-run')) {
                    $this->line(sprintf('%8.1f KB  %s', $disk->size($path) / 1024, $path));
                    continue;
                }

                $result = $optimizer->optimizeExisting($path);
                if ($result) {
                    $count++;
                    $saved += $result['before'] - $result['after'];
                    $this->line(sprintf('%8.1f KB -> %8.1f KB  %s', $result['before'] / 1024, $result['after'] / 1024, $path));
                }
            }
        }

        if (!$this->option('dry-run')) {
            $this->info(sprintf('Optimized %d files, saved %.1f MB', $count, $saved / 1048576));
        }

        return self::SUCCESS;
    }
}
