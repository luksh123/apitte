<?php declare(strict_types = 1);

namespace Apitte\OpenApi\SchemaDefinition\Entity;

use Apitte\Core\Exception\Logical\InvalidArgumentException;
use Apitte\Core\Exception\Logical\InvalidStateException;
use DateTimeInterface;
use Nette\Utils\Reflection;
use Nette\Utils\Strings;
use Nette\Utils\Type;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionFunctionAbstract;
use ReflectionProperty;
use Reflector;
use RuntimeException;

class EntityAdapter implements IEntityAdapter
{

	protected array $schemasComponents = [];

	public function getMetadataWithComponents(string $type): array
	{
		$isComponent = $this->isComponentClass($type);
		$componentName = $this->getComponentName($type);

		// Placeholder - self-references of the root entity resolve to $ref
		if ($isComponent && !isset($this->schemasComponents[$componentName])) {
			$this->schemasComponents[$componentName] = [];
		}

		$schema = $this->getMetadata($type);

		if ($isComponent) {
			$this->schemasComponents[$componentName] = $schema;
		}

		return [
			'schema' => $schema,
			'components' => $this->schemasComponents
		];

	}

	/**
	 * @return mixed[]
	 */
	public function getMetadata(string $type): array
	{
		// Ignore brackets (not supported by schema)
		$type = str_replace(['(', ')'], '', $type);

		// Normalize null type
		$type = str_replace('?', 'null|', $type);

		// Union/intersection only at top level - generic arguments (array<string,int|null>) are resolved recursively
		$usesUnionType = count($this->splitTopLevel($type, '|')) > 1;
		$usesIntersectionType = count($this->splitTopLevel($type, '&')) > 1;

		// Get schema for all possible types
		if ($usesUnionType || $usesIntersectionType) {
			$types = array_values(array_filter($this->splitTopLevel($type, '|&'), fn (string $subType): bool => $subType !== ''));

			// Filter out duplicate definitions
			$types = array_map(fn (string $type): string => $this->normalizeType($type), $types);
			$types = array_unique($types);

			$metadata = [];
			$nullKey = array_search('null', $types, true);

			// Remove null from other types
			if ($nullKey !== false) {
				unset($types[$nullKey]);
				$metadata['nullable'] = true;
			}

			// Types contain single, nullable value
			if (count($types) === 1) {
				$subMetadata = $this->getSchemaOrRef(current($types));

				// Siblings of $ref are ignored, nullable has to be applied via allOf
				if (isset($subMetadata['$ref']) && isset($metadata['nullable'])) {
					return array_merge($metadata, ['allOf' => [$subMetadata]]);
				}

				return array_merge($metadata, $subMetadata);
			}

			$resolvedTypes = [];
			foreach ($types as $subType) {
				$resolvedTypes[] = $this->getSchemaOrRef($subType);
			}

			if ($usesUnionType && $usesIntersectionType) {
				$schemaCombination = 'anyOf';
			} elseif ($usesUnionType) {
				$schemaCombination = 'oneOf';
			} else {
				$schemaCombination = 'allOf';
			}

			$metadata[$schemaCombination] = $resolvedTypes;

			return $metadata;

		}

		// Get schema for array
		if (str_ends_with($type, '[]')) {
			// strip only the last brackets - float[][] is array of arrays
			$subType = substr($type, 0, -2);

			return [
				'type' => 'array',
				'items' => $this->getSchemaOrRef($subType),
			];

		}

		// Generic array (nested generics supported, e.g. array<string,array<string,float>>)
		//  array<V>, list<V>    -> JSON array of V
		//  array<K,V>           -> JSON object (map) with values V
		if (preg_match('~^(array|list|non-empty-array|non-empty-list)<(.+)>$~is', $type, $m)) {
			$arguments = array_map('trim', $this->splitTopLevel($m[2], ','));
			$valueType = end($arguments);

			if (count($arguments) === 1) {
				return [
					'type' => 'array',
					'items' => $this->getSchemaOrRef($valueType),
				];
			}

			return [
				'type' => 'object',
				'additionalProperties' => $this->getSchemaOrRef($valueType),
			];

		}
		
		// Get schema for class
		if (class_exists($type)) {
			// String is converted to DateTimeInterface internally in core
			if (is_subclass_of($type, DateTimeInterface::class)) {
				return [
					'type' => 'string',
					'format' => 'date-time',
				];
			}

			return [
				'type' => 'object',
				'properties' => $this->getProperties($type),
			];
		}

		$lower = strtolower($type);

		// For php and phpstan is mixed absolutely anything, including null -> write in schema property accepts anything
		if ($lower === 'mixed') {
			return [
				'nullable' => true,
			];
		}

		if ($lower === 'object' || interface_exists($type)) {
			return [
				'type' => 'object',
			];
		}

		// Get schema for scalar type
		return [
			'type' => $this->phpScalarTypeToOpenApiType($type),
		];
	}

	/**
	 * @return mixed[]
	 */
	protected function getProperties(string $type): array
	{
		if (!class_exists($type)) {
			return [];
		}

		$ref = new ReflectionClass($type);
		$properties = $ref->getProperties(ReflectionProperty::IS_PUBLIC);
		$data = [];

		foreach ($properties as $property) {
			$propertyType = $this->getPropertyType($property) ?? 'string';

			$data[$property->getName()] = $this->getSchemaOrRef($propertyType);
		}

		return $data;

	}

	/**
	 * Classes are stored in components and referenced by $ref (supports recursive structures),
	 * other types are inlined
	 *
	 * @return mixed[]
	 */
	protected function getSchemaOrRef(string $type): array
	{
		if (!$this->isComponentClass($type)) {
			return $this->getMetadata($type);
		}

		$componentName = $this->getComponentName($type);

		// Component is already resolved or its resolving is in progress (recursion)
		if (!isset($this->schemasComponents[$componentName])) {
			$this->schemasComponents[$componentName] = [];
			$this->schemasComponents[$componentName] = $this->getMetadata($type);
		}

		return ['$ref' => '#/components/schemas/' . $componentName];
	}

	/**
	 * Splits type by delimiters only at top level (outside of generic <...> brackets)
	 *
	 * @return string[]
	 */
	protected function splitTopLevel(string $type, string $delimiters): array
	{
		$parts = [];
		$current = '';
		$depth = 0;

		foreach (str_split($type) as $char) {
			if ($char === '<') {
				$depth++;
			} elseif ($char === '>') {
				$depth--;
			} elseif ($depth === 0 && str_contains($delimiters, $char)) {
				$parts[] = $current;
				$current = '';
				continue;
			}

			$current .= $char;
		}

		$parts[] = $current;

		return $parts;
	}

	protected function isComponentClass(string $type): bool
	{
		return class_exists($type) && !is_subclass_of($type, DateTimeInterface::class);
	}

	protected function getComponentName(string $type): string
	{
		return preg_replace('/\W/', '', ucwords($type));
	}

	/**
	 * Converts scalar types (including phpdoc types and reserved words) to open api types
	 */
	protected function phpScalarTypeToOpenApiType(string $type): string
	{
		// Mixed and null not included, they are handled their own special way
		static $map = [
			'int' => 'integer',
			'float' => 'number',
			'bool' => 'boolean',
			'string' => 'string',
			'array' => 'array',
		];

		$type = $this->normalizeType($type);
		$lower = strtolower($type);

		if (!array_key_exists($lower, $map)) {
			throw new InvalidArgumentException(sprintf('Unsupported or unconvertible variable type \'%s\'', $type));
		}

		return $map[$lower];
	}

	protected function normalizeType(string $type): string
	{
		static $map = [
			'integer' => 'int',
			'double' => 'float',
			'numeric' => 'float',
			'boolean' => 'bool',
			'false' => 'bool',
			'true' => 'bool',
		];

		return $map[strtolower($type)] ?? $type;
	}

	private function getPropertyType(ReflectionProperty $property): ?string
	{
		$nativeType = null;
		if (PHP_VERSION_ID >= 70400 && ($type = Type::fromReflection($property)) !== null) {
			$nativeType = $this->getNativePropertyType($type, $property);
			// If type is array/mixed or union/intersection of it, try to get more information from annotations
			if (!preg_match('#[|&]?(array|mixed)[|&]?#', $nativeType)) {
				return $nativeType;
			}
		}

		$annotation = $this->parseAnnotation($property, 'var');

		if ($annotation === null) {
			return $nativeType;
		}

		if (($type = preg_replace('#\s.*#', '', $annotation)) !== null) {
			$class = Reflection::getPropertyDeclaringClass($property);

			return preg_replace_callback('#[\w\\\\-]+#', function ($m) use ($class): string {
				static $phpdocKnownTypes = [
					// phpcs:disable
					'bool', 'boolean', 'false', 'true',
					'int', 'integer',
					'float', 'double',
					'string', 'numeric', 'mixed', 'object',
					'array', 'list', 'non-empty-array', 'non-empty-list', 'null',
					// phpcs:enable
				];

				$lower = $m[0];

				if (in_array($lower, $phpdocKnownTypes, true)) {
					return $this->normalizeType($lower);
				}

				if (in_array($lower, ['static', 'self'], true)) {
					return $class->getName();
				}

				return Reflection::expandClassName($m[0], $class);
			}, $type);
		}

		return null;
	}

	/**
	 * @param ReflectionClass|ReflectionClassConstant|ReflectionProperty|ReflectionFunctionAbstract $ref
	 */
	private function parseAnnotation(Reflector $ref, string $name): ?string
	{
		if (!Reflection::areCommentsAvailable()) {
			throw new InvalidStateException('You have to enable phpDoc comments in opcode cache.');
		}


		// value ends at first whitespace outside of generic <...> brackets (array<string, float> is one value)
		$re = '#[\s*]@' . preg_quote($name, '#') . '(?=\s|$)(?:[ \t]+((?:[^@\s<]|(<(?:[^<>]|(?2))*>))+))?#';

		if ($ref->getDocComment() && preg_match($re, trim($ref->getDocComment(), '/*'), $m)) {
			return isset($m[1]) ? preg_replace('#\s+#', '', $m[1]) : null;
		}

		return null;
	}

	private function getNativePropertyType(Type $type, ReflectionProperty $property): string
	{
		if ($type->isSimple() && count($type->getNames()) === 1) {
			return $type->getNames()[0];
		}

		if ($type->isUnion() || ($type->isSimple() && count($type->getNames()) === 2) // nullable type is simple but returns name of type and null in names
		) {
			return implode('|', $type->getNames());
		}

		if ($type->isIntersection()) {
			return implode('&', $type->getNames());
		}

		throw new RuntimeException(sprintf('Could not parse type "%s"', $property));
	}

}
