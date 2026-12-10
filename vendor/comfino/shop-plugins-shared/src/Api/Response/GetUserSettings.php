<?php

declare(strict_types=1);

namespace Comfino\Api\Response;

class GetUserSettings extends Base
{
    /**
     * @var array<string, mixed>
     */
    public $flags;

    /**
     * @param mixed[]|string|bool|null|float|int $deserializedResponseBody
     */
    protected function processResponseBody($deserializedResponseBody): void
    {
        $this->checkResponseType($deserializedResponseBody, 'array');
        $this->checkResponseStructure($deserializedResponseBody, ['flags']);
        $this->checkResponseType($deserializedResponseBody['flags'], 'array', 'flags');

        $this->flags = $deserializedResponseBody['flags'];
    }

    /**
     * @param string $flag
     */
    public function hasFlag($flag): bool
    {
        return array_key_exists($flag, $this->flags);
    }

    /**
     * @return array<string, mixed>
     * @param string $flag
     */
    public function getFlagAttributes($flag): array
    {
        return is_array($this->flags[$flag] ?? null) ? $this->flags[$flag] : [];
    }
}
