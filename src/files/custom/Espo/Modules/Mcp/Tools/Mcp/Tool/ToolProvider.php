<?php
/************************************************************************
* This file is part of MCP extension for EspoCRM.
*
* MCP extension for EspoCRM.
* Copyright (C) 2026 EspoCRM, Inc.
* Website: https://www.espocrm.com
*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU Affero General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU Affero General Public License for more details.
*
* You should have received a copy of the GNU Affero General Public License
* along with this program. If not, see <https://www.gnu.org/licenses/>.
*
* The interactive user interfaces in modified source and object code versions
* of this program must display Appropriate Legal Notices, as required under
* Section 5 of the GNU Affero General Public License version 3.
*
* In accordance with Section 7(b) of the GNU Affero General Public License version 3,
* these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
************************************************************************/

namespace Espo\Modules\Mcp\Tools\Mcp\Tool;

use Espo\Modules\Mcp\Entities\Endpoint;
use Espo\Modules\Mcp\Entities\Feature;
use Espo\Modules\Mcp\Tools\Feature\DataFactory;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\BadFeatureData;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\NotEnabled;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\NoUserAccess;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\UnsupportedFeatureValue;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\UnsupportedType;
use Espo\Modules\Mcp\Tools\Feature\ToolDefinitionProviderFactory;
use Espo\Modules\Mcp\Tools\Mcp\Exceptions\InternalError;
use Espo\Modules\Mcp\Tools\Mcp\Exceptions\InvalidParamsError;
use Espo\Modules\Mcp\Tools\Mcp\Schema\Tool\Tool;
use Espo\Modules\Mcp\Tools\Mcp\Util\Cache\DataCacheAccess;

class ToolProvider
{
    private const int NAME_MAX_LENGTH = 128;

    /**
     * @param DataCacheAccess<ToolEnvelope[]> $dataCacheAccess
     */
    public function __construct(
        private Endpoint $endpoint,
        private DataFactory $dataFactory,
        private ToolDefinitionProviderFactory $toolSchemaProviderFactory,
        private DataCacheAccess $dataCacheAccess,
        private CacheKeyProvider $cacheKeyProvider,
        private MetadataProvider $metadataProvider,
    ) {
        $this->dataCacheAccess->init(
            key: $this->cacheKeyProvider->get(),
        );
    }

    /**
     * @throws InternalError
     * @throws InvalidParamsError
     */
    public function get(string $name): ToolEnvelope
    {
        foreach ($this->getEnvelopeAll() as $item) {
            if ($item->tool->name !== $name) {
                continue;
            }

            return $item;
        }

        throw new InvalidParamsError("Tool `$name` not found.");
    }

    /**
     * @return Tool[]
     * @throws InternalError
     */
    public function getAll(): array
    {
        $tools = [];

        foreach ($this->getEnvelopeAll() as $item) {
            $tools[] = $item->tool;
        }

        return $tools;
    }

    /**
     * @return ToolEnvelope[]
     * @throws InternalError
     */
    private function getEnvelopeAll(): array
    {
        return $this->dataCacheAccess->get(
            loader: function () {
                $tools = [];

                foreach ($this->endpoint->getFeatures() as $feature) {
                    if (!$feature->isActive()) {
                        continue;
                    }

                    $featureTools = $this->getForFeature($feature);

                    array_push($tools, ...$featureTools);
                }

                return $tools;
            },
        );
    }

    /**
     * @return ToolEnvelope[]
     * @throws InternalError
     */
    private function getForFeature(Feature $feature): array
    {
        try {
            $data = $this->dataFactory->createForFeature($feature);
        } catch (BadFeatureData|UnsupportedType $e) {
            throw new InternalError("Could not create data object.", previous: $e);
        }

        $providerItems = $this->createProviders($feature);

        $envelopes = [];

        foreach ($providerItems as $item) {
            try {
                $tool = $item->provider->get($data);
            } catch (UnsupportedFeatureValue $e) {
                throw new InternalError("Unsupported feature value.", previous: $e);
            } catch (NoUserAccess|NotEnabled) {
                continue;
            }

            $envelopes[] = new ToolEnvelope(
                tool: $tool,
                featureId: $feature->getId(),
                subName: $item->subName,
            );
        }

        $type = $feature->getType();

        $names = [];

        foreach ($envelopes as $envelope) {
            $tool = $envelope->tool;

            if (strlen($tool->name) > self::NAME_MAX_LENGTH) {
                throw new InternalError("Tool `$tool->name` name length should be not longer than 64 characters.");
            }

            if ($tool->name !== $type && !str_starts_with($tool->name, $type . '_')) {
                throw new InternalError("Tool `$tool->name` name must be `$type` or start with `{$type}_`.");
            }

            if (array_key_exists($tool->name, $names)) {
                throw new InternalError("Tool `$tool->name` has a duplicate. Set a different name.");
            }

            $names[$tool->name] = true;
        }

        return $envelopes;
    }

    /**
     * @return ProviderEnvelope[]
     * @throws InternalError
     */
    private function createProviders(Feature $feature): array
    {
        $output = [];

        $subToolNames = $this->getSubToolNames($feature);

        $hasMultiTool = $subToolNames !== null;
        $hasSingleTool = $this->metadataProvider->getToolDefinitionProviderClassName($feature->getType()) !== null;

        if ($hasMultiTool && $hasSingleTool) {
            throw new InternalError("Feature cannot have both 'tools' and 'tool'.");
        }

        foreach (($subToolNames ?? []) as $toolName) {
            try {
                $provider = $this->toolSchemaProviderFactory->create($feature->getType(), $toolName);
            } catch (UnsupportedType $e) {
                $message =
                    "Could not create tool schema provider for feature '{$feature->getId()}', tool '$toolName'.";

                throw new InternalError($message, previous: $e);
            }

            $output[] = new ProviderEnvelope($provider, $toolName);
        }

        if ($hasSingleTool) {
            try {
                $provider = $this->toolSchemaProviderFactory->create($feature->getType());
            } catch (UnsupportedType $e) {
                $message = "Could not create tool schema provider for feature '{$feature->getId()}'.";

                throw new InternalError($message, previous: $e);
            }

            $output[] = new ProviderEnvelope($provider);
        }

        if ($output === []) {
            throw new InternalError("No tools defined for feature type '{$feature->getType()}'.");
        }

        return $output;
    }

    /**
     * @return ?string[]
     */
    private function getSubToolNames(Feature $feature): ?array
    {
        return $this->metadataProvider->getSubToolNames($feature->getType());
    }
}
