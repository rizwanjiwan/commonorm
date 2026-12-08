<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Mapping;

use InvalidArgumentException;
use rizwanjiwan\commonorm\Configuration;

/** Reads code-generation definitions before entity classes exist; Doctrine owns runtime metadata loading. */
class MappingReader
{
    /** Load one entity per conventional Doctrine mapping file.
     * Composite identifiers may contain one generated integer component. Validate that contract
     * here so PHP generation and physical schema preparation reject the same unsupported shapes.
     * @param Configuration $configuration Project owning the source mappings.
     * @return array<class-string, Model> Models keyed by their concrete class name.
     * @throws InvalidArgumentException If mappings are invalid or use generation features not yet supported.
     */
    public function read(Configuration $configuration): array
    {
        $models = [];
        $paths = glob($configuration->mappingDirectory.'/*.dcm.xml') ?: [];
        sort($paths);
        foreach ($paths as $path) {
            $document = Xml::load($path);
            $entities = Xml::children($document->documentElement, 'entity');
            if (count($entities) !== 1 || count(Xml::children($document->documentElement)) !== 1) {
                throw new InvalidArgumentException('Generation requires one concrete entity per .dcm.xml file: '.$path);
            }
            $entity = $entities[0];
            $entityOptions = Xml::options($entity);
            $class = $entity->getAttribute('name');
            $prefix = $configuration->namespace.'\\entities\\';
            $shortName = str_starts_with($class, $prefix) ? substr($class, strlen($prefix)) : '';
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $shortName) || basename($path) !== str_replace('\\', '.', $class).'.dcm.xml' || isset($models[$class])) {
                throw new InvalidArgumentException('Mapping class, namespace, or filename conflicts in '.$path.'.');
            }
            $expectedRepository = $configuration->namespace.'\\repositories\\'.$shortName.'Repository';
            if ($entity->getAttribute('repository-class') !== $expectedRepository) {
                throw new InvalidArgumentException('Set repository-class="'.$expectedRepository.'" on '.$class.'.');
            }
            if ($entity->hasAttribute('inheritance-type')) {
                throw new InvalidArgumentException('Entity inheritance generation is not supported: '.$class);
            }
            $fields = [];
            $associations = [];
            $associationIds = [];
            foreach (Xml::children($entity, 'id') as $id) {
                if (Xml::boolean($id, 'association-key')) {
                    $associationIds[] = $id->getAttribute('name');
                }
            }
            foreach (Xml::children($entity) as $element) {
                $tag = $element->localName;
                if ($tag === 'field' || ($tag === 'id' && !Xml::boolean($element, 'association-key'))) {
                    if ($element->hasAttribute('enum-type')) { throw new InvalidArgumentException('Native PHP enum generation is not yet supported; use schema-owned ordinal label options.'); }
                    $options = Xml::options($element);
                    $generated = ($options['commonormGenerated'] ?? 'false') === 'true';
                    foreach (Xml::children($element, 'generator') as $generator) {
                        $strategy = $generator->getAttribute('strategy') ?: 'AUTO';
                        if (!in_array($strategy, ['AUTO', 'IDENTITY', 'NONE'], true)) {
                            throw new InvalidArgumentException('Unsupported identifier strategy '.$strategy.'.');
                        }
                        $generated = $strategy !== 'NONE';
                    }
                    $field = new Field($element->getAttribute('name'), $element->getAttribute('column') ?: $element->getAttribute('name'), $element->getAttribute('type') ?: 'string', Xml::boolean($element, 'nullable'), $tag === 'id', $generated, $element->hasAttribute('length') ? (int) $element->getAttribute('length') : null, $options);
                    $field->phpType();
                    $fields[] = $field;
                } elseif ($tag === 'many-to-one' || $tag === 'one-to-one') {
                    $joins = Xml::children($element, 'join-column');
                    if (count($joins) !== 1 || $element->hasAttribute('mapped-by')) {
                        throw new InvalidArgumentException('Generation currently requires owning, single-column associations: '.$class);
                    }
                    $join = $joins[0];
                    $name = $element->getAttribute('field');
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                        throw new InvalidArgumentException('Invalid association property '.$name.'.');
                    }
                    $associations[] = new Association($name, $element->getAttribute('target-entity'), $join->getAttribute('name'), $join->getAttribute('referenced-column-name') ?: 'id', $entityOptions['commonormScalarNames'][$name] ?? $name.'Id', Xml::boolean($join, 'nullable', true), in_array($name, $associationIds, true));
                } elseif (in_array($tag, ['embedded', 'one-to-many', 'many-to-many', 'attribute-overrides', 'association-overrides', 'discriminator-column', 'discriminator-map'], true)) {
                    throw new InvalidArgumentException('Generation does not yet support '.$tag.' in '.$class.'.');
                }
            }
            $identifierCount = count($associationIds);
            $generatedFields = [];
            foreach ($fields as $field) {
                if ($field->identifier) { $identifierCount++; }
                if ($field->generated) { $generatedFields[] = $field; }
            }
            if ($identifierCount > 1 && $generatedFields !== []) {
                // Generation and schema commands read this same boundary. Reject unsupported shapes
                // before either emits PHP or replaces a physical key with an ambiguous identity column.
                $generated = $generatedFields[0];
                if (count($generatedFields) !== 1 || !$generated->identifier || $generated->labels() !== []
                    || !in_array($generated->type, ['integer', 'smallint', 'bigint', 'commonorm_tinyint'], true)) {
                    throw new InvalidArgumentException('Composite identifiers require exactly one generated integer component: '.$class.'.');
                }
            }
            $models[$class] = new Model($class, $entity->getAttribute('table') ?: strtolower(substr($class, strrpos($class, '\\') + 1)), $fields, $associations, $path);
        }
        if ($models === []) {
            throw new InvalidArgumentException('No Doctrine .dcm.xml mappings found in '.$configuration->mappingDirectory.'.');
        }
        return $models;
    }
}
