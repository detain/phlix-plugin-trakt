<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support;

use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use ReflectionMethod;

/**
 * White-box seam onto the plugin's RAW token-bearing settings state.
 *
 * phlix-trakt-025 (S-trakt-15) moved TraktPlugin::getSettings() off the
 * public surface: it is protected now, and the redacted
 * getSettingsForSpa() projection is the only settings view that leaves the
 * plugin publicly. Custody, refresh, and adoption assertions still need to
 * read the live in-memory token values, so they reach the accessor through
 * the same ReflectionMethod::invoke idiom the file already uses for
 * executeScrobble. Single authority: one seam for every raw-state test,
 * never per-file copies that can drift.
 */
trait RawSettingsSeam
{
    protected function rawSettings(TraktPlugin $plugin): TraktSettings
    {
        $raw = (new ReflectionMethod(TraktPlugin::class, 'getSettings'))->invoke($plugin);
        assert($raw instanceof TraktSettings);

        return $raw;
    }
}
