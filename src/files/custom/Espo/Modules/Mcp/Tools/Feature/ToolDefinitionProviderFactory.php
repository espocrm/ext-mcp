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

namespace Espo\Modules\Mcp\Tools\Feature;

use Espo\Core\InjectableFactory;
use Espo\Modules\Mcp\Tools\Feature\Exceptions\UnsupportedType;
use Espo\Modules\Mcp\Tools\Mcp\BindingProvider;
use Espo\Modules\Mcp\Tools\Mcp\Tool\MetadataProvider;

class ToolDefinitionProviderFactory
{
    public function __construct(
        private InjectableFactory $injectableFactory,
        private BindingProvider $bindingProvider,
        private MetadataProvider $metadataProvider,
    ) {}

    /**
     * @return ToolDefinitionProvider<Data>
     * @throws UnsupportedType
     */
    public function create(string $type, ?string $toolName = null): ToolDefinitionProvider
    {
        $className = $this->getClassName($type, $toolName);

        return $this->injectableFactory->createWithBinding($className, $this->bindingProvider->get());
    }

    /**
     * @return class-string<ToolDefinitionProvider<Data>>
     * @throws UnsupportedType
     */
    private function getClassName(string $type, ?string $name): string
    {
        if ($name !== null) {
            if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1) {
                throw new UnsupportedType("Tool key must be in camelCase, contain only letters and digits.");
            }

            $className = $this->metadataProvider->getSubToolDefinitionProviderClassName($type, $name);

            if (!$className) {
                throw new UnsupportedType("Unsupported tool '$type' '$name'.");
            }

            return $className;
        }

        $className = $this->metadataProvider->getToolDefinitionProviderClassName($type);

        if (!$className) {
            throw new UnsupportedType("Unsupported type '$type'.");
        }

        return $className;
    }
}
