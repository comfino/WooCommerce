<?php

declare(strict_types=1);

namespace Comfino\Extended\Api\Request;

use Comfino\Api\Request;

class GetLatestPluginRelease extends Request
{
    public const UPDATE_NOTICE_PARAM = 'updateNotice';

    /**
     * @param string $platform
     * @param array<string, mixed>|null $updateNotice
     */
    public function __construct(string $platform, ?array $updateNotice = null)
    {
        $this->setRequestMethod('GET');
        $this->setApiEndpointPath(sprintf('plugin-releases/%s/latest', $platform));

        if (!empty($updateNotice)) {
            $encoded = json_encode($updateNotice, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            if (is_string($encoded)) {
                $this->setRequestParams([self::UPDATE_NOTICE_PARAM => $encoded]);
            }
        }
    }

    protected function prepareRequestBody(): ?array
    {
        return null;
    }
}
