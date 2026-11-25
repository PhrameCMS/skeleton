<?php

declare(strict_types=1);

/**
 * Project-local PhrameCMS modules.
 *
 * Return a list of PhrameCms\Core\Contract\ModuleInterface instances or
 * zero-argument ModuleInterface class-strings to register automatically across
 * HTTP (public/index.php), CLI (bin/phrame), and MCP (bin/phrame-mcp):
 *
 *   return [
 *       App\Module\BlogModule::class,
 *       new App\Module\CustomModule(featureFlag: true),
 *   ];
 *
 * Installed Composer packages declaring `extra.phramecms.modules` are
 * discovered automatically unless PHRAME_DISCOVER_COMPOSER_MODULES=0.
 */
return [];
