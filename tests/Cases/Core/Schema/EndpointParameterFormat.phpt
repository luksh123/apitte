<?php declare(strict_types = 1);

require_once __DIR__ . '/../../../bootstrap.php';

use Apitte\Core\Annotation\Controller\RequestParameter;
use Apitte\Core\DI\Loader\NeonLoader;
use Apitte\Core\Schema\Endpoint;
use Apitte\Core\Schema\EndpointParameter;
use Apitte\Core\Schema\SchemaBuilder;
use Apitte\Core\Schema\Serialization\ArrayHydrator;
use Apitte\Core\Schema\Serialization\ArraySerializer;
use Apitte\OpenApi\SchemaDefinition\CoreDefinition;
use Apitte\OpenApi\SchemaDefinition\Entity\EntityAdapter;
use Contributte\Tester\Toolkit;
use Tester\Assert;

// Attribute: format is optional
Toolkit::test(function (): void {
	Assert::null((new RequestParameter(name: 'id', type: 'int'))->getFormat());
	Assert::same('int64', (new RequestParameter(name: 'id', type: 'int', format: 'int64'))->getFormat());
});

// Schema: format survives serialization / hydration and is in OpenAPI parameter schema
Toolkit::test(function (): void {
	$builder = new SchemaBuilder();
	$controller = $builder->addController('c1-class');
	$controller->setPath('c1');

	$method = $controller->addMethod('m1');
	$method->addHttpMethod(Endpoint::METHOD_GET);
	$method->setPath('{id}/{code}');

	$id = $method->addParameter('id', EndpointParameter::TYPE_INTEGER);
	$id->setFormat('int64');
	$method->addParameter('code', EndpointParameter::TYPE_STRING);

	$schema = (new ArrayHydrator())->hydrate((new ArraySerializer())->serialize($builder));
	$parameters = $schema->getEndpoints()[0]->getParameters();

	Assert::same('int64', $parameters['id']->getFormat());
	Assert::null($parameters['code']->getFormat());

	$openApi = (new CoreDefinition($schema, new EntityAdapter()))->load();
	$openApiParameters = $openApi['paths']['/c1/{id}/{code}']['get']['parameters'];

	Assert::same(['type' => 'integer', 'format' => 'int64'], $openApiParameters[0]['schema']);
	Assert::same(['type' => 'string'], $openApiParameters[1]['schema']);
});

// Neon: format is loaded from parameter settings
Toolkit::test(function (): void {
	$loader = new NeonLoader([
		'c1-class' => [
			'path' => 'c1',
			'methods' => [
				'm1' => [
					'path' => '{id}/{code}',
					'methods' => ['GET'],
					'parameters' => [
						'id' => ['type' => 'int', 'format' => 'int64'],
						'code' => ['type' => 'string'],
					],
				],
			],
		],
	]);

	$parameters = $loader->load(new SchemaBuilder())->getControllers()['c1-class']->getMethods()['m1']->getParameters();

	Assert::same('int64', $parameters['id']->getFormat());
	Assert::null($parameters['code']->getFormat());
});
