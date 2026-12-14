<?php

declare (strict_types=1);
/**
 * It's free open-source software released under the MIT License.
 *
 * @author Anatoly Fenric <anatoly@fenric.ru>
 * @copyright Copyright (c) 2018, Anatoly Fenric
 * @license https://github.com/sunrise-php/http-server-request/blob/master/LICENSE
 * @link https://github.com/sunrise-php/http-server-request
 */
namespace ComfinoExternal\Sunrise\Http\ServerRequest;

use function strncmp;
use function strtolower;
use function strtr;
use function substr;
use function ucwords;
/**
     * @param array $server
     * @return array<string, string>
     */
function request_headers(array $server): array
{
    if (!isset($server['HTTP_CONTENT_LENGTH']) && isset($server['CONTENT_LENGTH'])) {
        $server['HTTP_CONTENT_LENGTH'] = $server['CONTENT_LENGTH'];
    }
    
    if (!isset($server['HTTP_CONTENT_TYPE']) && isset($server['CONTENT_TYPE'])) {
        $server['HTTP_CONTENT_TYPE'] = $server['CONTENT_TYPE'];
    }
    $result = [];
    foreach ($server as $key => $value) {
        if (!is_string($key) || 0 != strncmp('HTTP_', $key, 5)) {
            continue;
        }
        $name = strtr(substr($key, 5), '_', '-');
        $name = ucwords(strtolower($name), '-');
        $result[$name] = $value;
    }
    return $result;
}
