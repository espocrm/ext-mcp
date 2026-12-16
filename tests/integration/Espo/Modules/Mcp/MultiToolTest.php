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

namespace integration\Espo\Modules\Mcp;

use Espo\Core\Acl\Table;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Authentication\Logins\ApiKey;
use Espo\Core\Utils\Json;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Mcp\Entities\Endpoint;
use Espo\Modules\Mcp\Entities\Feature;
use Espo\Modules\Mcp\Tools\Feature\Features\CreatePost\CreatePostData;
use Espo\Modules\Mcp\Tools\Mcp\Api\PostEntry;
use Espo\Modules\Mcp\Tools\Mcp\Method;
use Espo\Modules\Mcp\Tools\Mcp\Scope;
use RuntimeException;
use stdClass;
use tests\integration\Core\BaseTestCase;
use tests\integration\Espo\Modules\Mcp\MultiTool\FirstToolDefinitionProvider;
use tests\integration\Espo\Modules\Mcp\MultiTool\FirstToolProcessor;
use tests\integration\Espo\Modules\Mcp\MultiTool\SecondToolDefinitionProvider;
use tests\integration\Espo\Modules\Mcp\MultiTool\SecondToolProcessor;

class MultiToolTest extends BaseTestCase
{
    private const string TEST_API_KEY = 'test-key';
    private const string SLUG = 'test';

    private const string TYPE = 'MultiTest';

    private PostEntry $apiAction;

    public function testListAndCall(): void
    {
        $this->prepare([
            Account::ENTITY_TYPE => [
                Table::ACTION_READ => Table::LEVEL_ALL,
            ],
        ]);

        $tools = $this->listTools();

        $this->assertArrayHasKey(FirstToolDefinitionProvider::NAME, $tools);
        $this->assertArrayHasKey(SecondToolDefinitionProvider::NAME, $tools);

        $result = $this->callTool(FirstToolDefinitionProvider::NAME, (object) ['value' => 'test']);

        $this->assertFalse($result->isError ?? false, Json::encode($result));
        $this->assertEquals('first', $result->structuredContent->processor);
        $this->assertEquals('test', $result->structuredContent->value);
        $this->assertEquals([Account::ENTITY_TYPE], $result->structuredContent->entityTypes);

        $result = $this->callTool(SecondToolDefinitionProvider::NAME, (object) []);

        $this->assertFalse($result->isError ?? false, Json::encode($result));
        $this->assertEquals('second', $result->structuredContent->processor);
        $this->assertEquals([Account::ENTITY_TYPE], $result->structuredContent->entityTypes);

        // Input schema of the specific sub tool is applied.
        $result = $this->callTool(FirstToolDefinitionProvider::NAME, (object) []);

        $this->assertTrue($result->isError);
    }

    public function testNoAccessToOneTool(): void
    {
        $this->prepare([
            Account::ENTITY_TYPE => false,
        ]);

        $tools = $this->listTools();

        $this->assertArrayHasKey(FirstToolDefinitionProvider::NAME, $tools);
        $this->assertArrayNotHasKey(SecondToolDefinitionProvider::NAME, $tools);

        $body = $this->call(Method::TOOLS_CALL, (object) [
            'name' => SecondToolDefinitionProvider::NAME,
            'arguments' => (object) [],
        ]);

        $this->assertObjectNotHasProperty('result', $body);
        $this->assertObjectHasProperty('error', $body);
    }

    /**
     * @param array<string, mixed> $scopeData
     */
    private function prepare(array $scopeData): void
    {
        $this->setConfigParams([
            'siteUrl' => 'http://localhost',
        ]);

        $metadata = $this->getMetadata();

        $metadata->set('app', 'mcpFeatures', [
            self::TYPE => [
                'tools' => [
                    'first' => [
                        'definitionProviderClassName' => FirstToolDefinitionProvider::class,
                        'processorClassName' => FirstToolProcessor::class,
                    ],
                    'second' => [
                        'definitionProviderClassName' => SecondToolDefinitionProvider::class,
                        'processorClassName' => SecondToolProcessor::class,
                    ],
                ],
                'record' => $metadata->get('app.mcpFeatures.' . CreatePostData::TYPE . '.record'),
            ],
        ]);

        $metadata->save();

        $apiUser = $this->createApiUser($scopeData);
        $endpoint = $this->createEndpoint($apiUser);

        $this->createFeature($endpoint);

        $this->authenticateApi();
    }

    private function createFeature(Endpoint $endpoint): void
    {
        $em = $this->getEntityManager();

        $em->saveEntity(
            $em->getRDBRepositoryByClass(Feature::class)->getNew()
                ->setType(self::TYPE)
                ->setData(new CreatePostData([Account::ENTITY_TYPE]))
                ->setEndpoint($endpoint)
        );
    }

    /**
     * @return array<string, stdClass>
     */
    private function listTools(): array
    {
        $body = $this->call(Method::TOOLS_LIST);

        $this->assertObjectHasProperty('result', $body, "Error: " . Json::encode($body->error ?? null));

        $output = [];

        foreach ($body->result->tools as $tool) {
            $output[$tool->name] = $tool;
        }

        return $output;
    }

    private function callTool(string $name, stdClass $arguments): stdClass
    {
        $body = $this->call(Method::TOOLS_CALL, (object) [
            'name' => $name,
            'arguments' => $arguments,
        ]);

        $this->assertObjectHasProperty('result', $body, "Error: " . Json::encode($body->error ?? null));

        return $body->result;
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function call(string $method, ?stdClass $params = null): stdClass
    {
        $response = $this->apiAction->process(
            $this->createEntryRequest(
                method: $method,
                id: '1',
                params: $params,
            ),
        );

        $body = Json::decode($response->getBody());

        if (!$body instanceof stdClass) {
            throw new RuntimeException("Bad response body: " . $response->getBody());
        }

        return $body;
    }

    private function authenticateApi(): void
    {
        $request = $this->createEntryRequest(
            method: Method::SERVER_DISCOVER,
            jsonrpc: '1.0',
        );

        $this->authenticate(
            method: ApiKey::NAME,
            request: $request,
        );

        $this->apiAction = $this->getInjectableFactory()->create(PostEntry::class);
    }

    private function createEntryRequest(
        string $method,
        ?string $jsonrpc = '2.0',
        ?string $id = null,
        ?stdClass $params = null,
    ): RequestWrapper {

        $protocolVersion = '2026-07-28';

        $body = [
            'method' => $method,
        ];

        if ($id !== null) {
            $body['id'] = $id;
        }

        if ($jsonrpc !== null) {
            $body['jsonrpc'] = $jsonrpc;
        }

        if ($params !== null) {
            $body['params'] = $params;
        }

        $body['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => $protocolVersion,
        ];

        return $this->createRequest(
            method: 'POST',
            headers: [
                'Content-Type' => 'application/json',
                'X-Api-Key' => self::TEST_API_KEY,
                'MCP-Protocol-Version' => $protocolVersion,
            ],
            body: Json::encode($body),
            routeParams: [
                'slug' => self::SLUG,
            ],
        );
    }

    private function createEndpoint(User $apiUser): Endpoint
    {
        $em = $this->getEntityManager();

        $endpoint = $em->getRDBRepositoryByClass(Endpoint::class)->getNew()
            ->setName('Test')
            ->setSlug(self::SLUG)
            ->setPublicDescription('Test.');
        $em->saveEntity($endpoint);

        $em->getRelation($endpoint, Endpoint::LINK_USERS)->relate($apiUser);

        return $endpoint;
    }

    /**
     * @param array<string, mixed> $scopeData
     */
    private function createApiUser(array $scopeData): User
    {
        return $this->createUser([
            User::FIELD_USER_NAME => 'api',
            User::FIELD_TYPE => User::TYPE_API,
            User::FIELD_AUTH_METHOD => User::AUTH_METHOD_API_KEY,
            User::FIELD_API_KEY => self::TEST_API_KEY,
        ], [
            Role::FIELD_DATA => [
                Scope::MCP => true,
                ...$scopeData,
            ],
        ]);
    }
}
