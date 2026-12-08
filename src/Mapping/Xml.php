<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Mapping;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use ReflectionClass;
use Doctrine\ORM\Mapping\Driver\XmlDriver;

/** Secure XML loading and standard Doctrine option conversion shared by import and generation. */
class Xml
{
    public const string XML_NAMESPACE = 'http://doctrine-project.org/schemas/orm/doctrine-mapping';

    /** Parse local XML without fetching external entities or schemas.
     * @param string $path Local mapping or Propel schema path.
     * @param bool $validate Whether to validate against Doctrine's installed XSD.
     * @return DOMDocument Parsed document.
     * @throws InvalidArgumentException If XML is invalid, has a DTD, or fails Doctrine validation.
     */
    public static function load(string $path, bool $validate = true): DOMDocument
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false || preg_match('/<!DOCTYPE|<!ENTITY/i', $contents)) {
            throw new InvalidArgumentException('Cannot read XML or external declarations are forbidden: '.$path);
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            if (!$document->loadXML($contents, LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new InvalidArgumentException('Invalid XML in '.$path.'.');
            }
            if ($validate) {
                $driverPath = (new ReflectionClass(XmlDriver::class))->getFileName();
                $schema = dirname($driverPath, 4).'/doctrine-mapping.xsd';
                if (!$document->schemaValidate($schema)) {
                    $messages = [];
                    foreach (libxml_get_errors() as $error) {
                        $messages[] = 'line '.$error->line.': '.trim($error->message);
                    }
                    throw new InvalidArgumentException('Invalid Doctrine XML in '.$path.': '.implode(' ', $messages));
                }
            }
            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Read direct element children, avoiding accidental matches in nested options.
     * @param DOMElement $parent Parent element.
     * @param string|null $name Optional local element name.
     * @return list<DOMElement> Matching direct children.
     */
    public static function children(DOMElement $parent, ?string $name = null): array
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && ($name === null || $child->localName === $name)) {
                $children[] = $child;
            }
        }
        return $children;
    }

    /** Decode Doctrine's standard nested option elements.
     * @param DOMElement $parent Element owning an optional options child.
     * @return array<string, mixed> Mapping option payload.
     */
    public static function options(DOMElement $parent): array
    {
        $options = [];
        foreach (self::children($parent, 'options') as $container) {
            $options = self::optionValues($container);
        }
        return $options;
    }

    /** Decode a nested options payload while retaining enum labels as exact strings.
     * @param DOMElement $parent Options or nested option element.
     * @return array<string|int, mixed> Doctrine option map or ordered numeric list.
     */
    private static function optionValues(DOMElement $parent): array
    {
        $values = [];
        foreach (self::children($parent, 'option') as $option) {
            $name = $option->getAttribute('name');
            $children = self::children($option, 'option');
            $value = $children === [] ? $option->textContent : self::optionValues($option);
            if (in_array($name, ['unsigned', 'fixed'], true)) {
                $value = $value === 'true' || $value === '1';
            }
            $values[$name] = $value;
        }
        return $values;
    }

    /** Interpret both boolean spellings accepted by Doctrine's XSD.
     * @param DOMElement $element Owning XML element.
     * @param string $attribute Boolean attribute name.
     * @param bool $default Value used when the attribute is absent.
     * @return bool Whether the attribute is true or one.
     */
    public static function boolean(DOMElement $element, string $attribute, bool $default = false): bool
    {
        return $element->hasAttribute($attribute) ? in_array($element->getAttribute($attribute), ['true', '1'], true) : $default;
    }
}
