<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Import;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Files;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Types\TimestampType;

/** Converts known Propel schema features into editable, XSD-valid Doctrine XML without loading Propel. */
class PropelImporter
{
    /** Propel's stable foreign-key name marker, also used to derive its supporting index name. */
    private const string FOREIGN_KEY_PREFIX = 'fk_';
    /** Marker substituted into a foreign-key name for an implicit MySQL index. */
    private const string FOREIGN_INDEX_PREFIX = 'fi_';
    /** Number of MD5 characters used by Propel 2's unnamed foreign-key signature. */
    private const int FOREIGN_KEY_HASH_LENGTH = 6;
    /** Propel vendor key whose index-level value controls the physical index kind. */
    private const string MYSQL_INDEX_TYPE = 'Index_type';
    /** Supported explicit MySQL full-text index declaration. */
    private const string FULLTEXT_INDEX_TYPE = 'FULLTEXT';

    private LoggerInterface $log;

    /** Use the consuming application's logger for import summaries.
     * @param Configuration $configuration Destination project configuration.
     * @return void
     */
    public function __construct(Configuration $configuration) { $this->log = $configuration->logger; }

    /** Import all tables after validating the complete input; never replay old migrations.
     * Database vendor defaults are inherited per table. Logical type casing and supported numeric
     * SQL spellings are normalized without passing raw SQL into the target mapping. Temporal SQL
     * overrides select physical storage; missing storage/default evidence is reported, never inferred
     * from requiredness or a current Propel generator. Junction tables
     * stay explicit entities. Table-level index hints are reported and never applied to every index.
     * Report source classes use explicit phpName or Propel's default underscore naming independently
     * of target overrides; a missing source namespace leaves the previous class unqualified.
     * @param string $path Existing Propel schema.xml.
     * @param Configuration $configuration Destination for editable Doctrine mappings.
     * @param array<string, string> $modelNames Optional table-name to target PHP-model-name overrides; source report names remain original.
     * @return ImportResult Exact counts and the operator-facing migration assumption.
     * @throws InvalidArgumentException If any schema feature cannot be preserved or a mapping already exists.
     * @throws \RuntimeException If writing fails.
     */
    public function import(string $path, Configuration $configuration, array $modelNames = []): ImportResult
    {
        $source = Xml::load($path, false);
        $database = $source->documentElement;
        if ($database->localName !== 'database') {
            throw new InvalidArgumentException('Expected a Propel database schema.');
        }
        $this->assertAttributes($database, ['name', 'defaultIdMethod', 'namespace', 'defaultPhpNamingMethod']);
        if ($database->hasAttribute('defaultPhpNamingMethod') && $database->getAttribute('defaultPhpNamingMethod') !== 'underscore') {
            throw new InvalidArgumentException('Unsupported defaultPhpNamingMethod; use explicit phpName attributes.');
        }
        $names = [];
        $tables = Xml::children($database, 'table');
        $databaseParameters = [];
        $databaseMysqlSource = false;
        foreach (Xml::children($database) as $child) {
            if ($child->localName === 'vendor') {
                foreach ($this->vendorParameters($child, ['Engine', 'Charset', 'Collate']) as $key => $value) { $databaseParameters[$key] = $value; }
                $databaseMysqlSource = true;
            } elseif ($child->localName !== 'table') {
                throw new InvalidArgumentException('Unsupported Propel database element '.$child->localName.'.');
            }
        }
        foreach ($tables as $table) {
            $name = $modelNames[$table->getAttribute('name')] ?? $table->getAttribute('phpName');
            if ($name === '') {
                $name = str_replace(' ', '', ucwords(str_replace('_', ' ', $table->getAttribute('name'))));
            }
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) || in_array($name, $names, true)) {
                throw new InvalidArgumentException('Invalid or duplicate model name '.$name.'.');
            }
            $names[$table->getAttribute('name')] = $name;
        }
        $outputs = [];
        $columns = 0;
        $enums = 0;
        $notices = [];
        foreach ($tables as $table) {
            $this->assertAttributes($table, ['name', 'idMethod', 'phpName', 'isCrossRef']);
            if ($table->hasAttribute('isCrossRef')) {
                $crossRef = $table->getAttribute('isCrossRef');
                if (!in_array($crossRef, ['true', 'false', '1', '0'], true)) { throw new InvalidArgumentException('Invalid Propel isCrossRef value '.$crossRef.'.'); }
                if ($crossRef === 'true' || $crossRef === '1') {
                    $notices[] = 'Imported isCrossRef table '.$table->getAttribute('name').' as an explicit entity with its complete identifier and owning foreign keys. Implicit many-to-many APIs are not generated.';
                }
            }
            $mysqlSource = $databaseMysqlSource || ($configuration->connection['driver'] ?? '') === 'pdo_mysql';
            $tableParameters = $databaseParameters;
            foreach (Xml::children($table, 'vendor') as $vendor) {
                foreach ($this->vendorParameters($vendor, ['Engine', 'Charset', 'Collate', self::MYSQL_INDEX_TYPE]) as $key => $value) {
                    if ($key === self::MYSQL_INDEX_TYPE) {
                        if ($value !== self::FULLTEXT_INDEX_TYPE) { throw new InvalidArgumentException('Unsupported vendor index type '.$value.'.'); }
                        $notices[] = 'MySQL table '.$table->getAttribute('name').' declares Index_type=FULLTEXT at table level. Propel applies Index_type per index; this table-level hint does not change index types.';
                    } else { $tableParameters[$key] = $value; }
                }
                $mysqlSource = true;
            }
            if ($table->hasAttribute('idMethod') && !in_array($table->getAttribute('idMethod'), ['native', 'none'], true)) {
                throw new InvalidArgumentException('Unsupported Propel identifier method.');
            }
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->formatOutput = true;
            $root = $document->createElementNS(Xml::XML_NAMESPACE, 'doctrine-mapping');
            $document->appendChild($root);
            $model = $names[$table->getAttribute('name')];
            $class = $configuration->namespace.'\\entities\\'.$model;
            $entity = $this->element($root, 'entity', ['name' => $class, 'table' => $table->getAttribute('name'), 'repository-class' => $configuration->namespace.'\\repositories\\'.$model.'Repository']);
            $entityOptions = $this->element($entity, 'options');
            foreach ($tableParameters as $key => $value) {
                $this->option($entityOptions, match ($key) { 'Engine' => 'engine', 'Charset' => 'charset', 'Collate' => 'collation' }, $value);
            }
            $scalarNames = null;
            $foreignColumns = [];
            $primaryColumns = [];
            foreach (Xml::children($table, 'column') as $column) {
                if ($column->getAttribute('primaryKey') === 'true') {
                    $primaryColumns[] = $column->getAttribute('name');
                }
            }
            foreach (Xml::children($table, 'foreign-key') as $foreign) {
                $this->assertAttributes($foreign, ['name', 'foreignTable', 'phpName', 'refPhpName', 'onDelete', 'onUpdate']);
                $references = Xml::children($foreign, 'reference');
                if (count($references) !== 1 || !isset($names[$foreign->getAttribute('foreignTable')])) {
                    throw new InvalidArgumentException('Import requires single-column foreign keys to an imported table.');
                }
                $reference = $references[0];
                $this->assertAttributes($reference, ['local', 'foreign']);
                $local = $reference->getAttribute('local');
                $foreignColumns[$local] = $foreign;
            }
            foreach (Xml::children($table, 'column') as $column) {
                $this->assertAttributes($column, ['name', 'phpName', 'type', 'size', 'primaryKey', 'required', 'sqlType', 'autoIncrement', 'valueSet', 'default', 'defaultValue', 'scale', 'precision']);
                $columns++;
                $columnName = $column->getAttribute('name');
                $property = lcfirst($column->getAttribute('phpName') ?: str_replace(' ', '', ucwords(str_replace('_', ' ', $columnName))));
                // Normalize once so defaults, enum handling, lengths, and physical type selection agree.
                $propelType = strtoupper(trim($column->getAttribute('type')));
                $type = $this->columnType($column, $propelType);
                if (in_array($propelType, ['TIMESTAMP', 'DATETIME'], true)) {
                    $temporalName = $table->getAttribute('name').'.'.$columnName;
                    if ($propelType === 'TIMESTAMP' && trim($column->getAttribute('sqlType')) === '') {
                        $notices[] = 'Column '.$temporalName.' has logical Propel TIMESTAMP without explicit physical storage. The provisional commonorm_timestamp mapping requests MySQL TIMESTAMP; older migrations may have used DATETIME. Check existing DDL and correct the editable mapping before baselining.';
                    }
                    if (!$column->hasAttribute('default') && !$column->hasAttribute('defaultValue')) {
                        $notices[] = 'Column '.$temporalName.' has no explicit temporal default in XML. No default is inferred, even when required. Check existing DDL for historical defaults before baselining.';
                    }
                }
                $isPrimary = in_array($columnName, $primaryColumns, true);
                $nullable = $column->getAttribute('required') !== 'true' && !$isPrimary;
                if (isset($foreignColumns[$columnName])) {
                    $foreign = $foreignColumns[$columnName];
                    $relationName = lcfirst($foreign->getAttribute('phpName') ?: $names[$foreign->getAttribute('foreignTable')]);
                    if ($isPrimary) {
                        $this->element($entity, 'id', ['name' => $relationName, 'association-key' => 'true']);
                    }
                    $relation = $this->element($entity, $isPrimary && count($primaryColumns) === 1 ? 'one-to-one' : 'many-to-one', ['field' => $relationName, 'target-entity' => $configuration->namespace.'\\entities\\'.$names[$foreign->getAttribute('foreignTable')]]);
                    $reference = Xml::children($foreign, 'reference')[0];
                    $join = $this->element($relation, 'join-column', ['name' => $columnName, 'referenced-column-name' => $reference->getAttribute('foreign'), 'nullable' => $nullable ? 'true' : 'false']);
                    if ($foreign->hasAttribute('onDelete')) { $join->setAttribute('on-delete', $foreign->getAttribute('onDelete')); }
                    if ($mysqlSource) {
                        $join->setAttribute('foreign-key-name', $this->foreignKeyName($table, $foreign));
                    } elseif ($foreign->getAttribute('name') !== '') {
                        $join->setAttribute('foreign-key-name', $foreign->getAttribute('name'));
                    }
                    if ($foreign->hasAttribute('onUpdate')) { throw new InvalidArgumentException('Doctrine XML import does not yet support foreign-key onUpdate.'); }
                    $scalarNames ??= $this->element($entityOptions, 'option', ['name' => 'commonormScalarNames']);
                    $this->option($scalarNames, $relationName, $property);
                } else {
                    $attributes = ['name' => $property, 'column' => $columnName, 'type' => $type];
                    if (!$isPrimary) { $attributes['nullable'] = $nullable ? 'true' : 'false'; }
                    if ($column->hasAttribute('size')) {
                        $attributes[in_array($propelType, ['DECIMAL', 'NUMERIC'], true) ? 'precision' : 'length'] = $column->getAttribute('size');
                    }
                    if ($propelType === 'LONGVARCHAR') { $attributes['length'] = '65535'; }
                    if ($propelType === 'CLOB') { $attributes['length'] = '4294967295'; }
                    foreach (['precision', 'scale'] as $attribute) {
                        if ($column->hasAttribute($attribute)) { $attributes[$attribute] = $column->getAttribute($attribute); }
                    }
                    $field = $this->element($entity, $isPrimary ? 'id' : 'field', $attributes);
                    if ($column->getAttribute('autoIncrement') === 'true' && count($primaryColumns) === 1) {
                        $this->element($field, 'generator', ['strategy' => 'IDENTITY']);
                    }
                    $options = $this->element($field, 'options');
                    if ($propelType === 'CHAR') { $this->option($options, 'fixed', 'true'); }
                    if (str_contains(strtolower($column->getAttribute('sqlType')), 'unsigned')) { $this->option($options, 'unsigned', 'true'); }
                    if ($column->getAttribute('autoIncrement') === 'true' && count($primaryColumns) > 1) { $this->option($options, 'commonormGenerated', 'true'); }
                    $labels = [];
                    if ($propelType === 'ENUM') {
                        $enums++;
                        $type = 'commonorm_enum_'.substr(hash('sha256', $class.'.'.$columnName), 0, 20);
                        $field->setAttribute('type', $type);
                        foreach (explode(',', $column->getAttribute('valueSet')) as $label) { $labels[] = trim($label); }
                        $enumOptions = $this->element($options, 'option', ['name' => 'commonormEnumValues']);
                        foreach ($labels as $ordinal => $label) { $this->option($enumOptions, (string) $ordinal, $label); }
                    }
                    if ($column->hasAttribute('default') || $column->hasAttribute('defaultValue')) {
                        $default = $column->hasAttribute('default') ? $column->getAttribute('default') : $column->getAttribute('defaultValue');
                        if ($propelType === 'BOOLEAN') {
                            $normalized = strtolower($default);
                            if (!in_array($normalized, ['true', 'false', '1', '0'], true)) { throw new InvalidArgumentException('Unsupported boolean default '.$default.'.'); }
                            $default = in_array($normalized, ['true', '1'], true) ? '1' : '0';
                        }
                        if ($labels !== []) {
                            $ordinal = array_search($default, $labels, true);
                            if ($ordinal === false) { throw new InvalidArgumentException('Unknown enum default '.$default.'.'); }
                            $default = (string) $ordinal;
                        }
                        $this->option($options, 'default', $default);
                    }
                    if (!$options->hasChildNodes()) { $field->removeChild($options); }
                }
            }
            foreach (Xml::children($table) as $child) {
                if ($child->localName === 'index' || $child->localName === 'unique') {
                    $this->assertAttributes($child, ['name']);
                    $unique = $child->localName === 'unique';
                    $containerName = $unique ? 'unique-constraints' : 'indexes';
                    $containers = Xml::children($entity, $containerName);
                    $container = $containers[0] ?? $this->element($entity, $containerName);
                    $indexColumns = [];
                    foreach (Xml::children($child, $unique ? 'unique-column' : 'index-column') as $indexColumn) {
                        $this->assertAttributes($indexColumn, ['name']);
                        $indexColumns[] = $indexColumn->getAttribute('name');
                    }
                    $index = $this->element($container, $unique ? 'unique-constraint' : 'index', ['name' => $child->getAttribute('name'), 'columns' => implode(',', $indexColumns)]);
                    foreach (Xml::children($child, 'vendor') as $vendor) {
                        foreach ($this->vendorParameters($vendor, [self::MYSQL_INDEX_TYPE]) as $value) {
                            if ($value !== self::FULLTEXT_INDEX_TYPE || $unique) { throw new InvalidArgumentException('Unsupported vendor index type '.$value.'.'); }
                            $index->setAttribute('flags', 'fulltext');
                        }
                    }
                } elseif (!in_array($child->localName, ['column', 'foreign-key', 'vendor'], true)) {
                    throw new InvalidArgumentException('Unsupported Propel table element '.$child->localName.'.');
                }
            }
            if ($mysqlSource) { $this->preserveMysqlIndexes($table, $entity, $primaryColumns); }
            $destination = $configuration->mappingDirectory.'/'.str_replace('\\', '.', $class).'.dcm.xml';
            if (is_file($destination)) { throw new InvalidArgumentException('Refusing to replace editable mapping '.$destination.'.'); }
            $outputs[$destination] = $document->saveXML();
        }
        foreach ($outputs as $destination => $contents) { Files::write($destination, $contents); }
        $report = "# Propel import report\n\n".ImportResult::MIGRATION_NOTICE."\n\n"
            ."XML cannot establish historical schema details absent from its declarations, including physical temporal storage, defaults, index prefixes, and column collations. Compare editable mappings with existing database DDL before baselining. Fresh DDL from a currently installed Propel version establishes generator agreement only.\n\n"
            .'Imported '.count($tables).' tables, '.$columns.' columns, and '.$enums." ordinal enums.\n\n"
            ."## Model changes\n\n| Table | Previous Propel model | New concrete model |\n| --- | --- | --- |\n";
        $sourceNamespace = $database->getAttribute('namespace');
        foreach ($tables as $table) {
            $tableName = $table->getAttribute('name');
            $previousModel = $table->getAttribute('phpName');
            if ($previousModel === '') {
                // Propel lowercases each underscore-separated word; target renames are independent.
                foreach (explode('_', $tableName) as $word) { $previousModel .= ucfirst(strtolower($word)); }
            }
            if ($sourceNamespace !== '') { $previousModel = $sourceNamespace.'\\'.$previousModel; }
            $report .= '| '.$tableName.' | '.$previousModel.' | '.$configuration->namespace.'\\entities\\'.$names[$tableName]." |\n";
        }
        if ($notices !== []) {
            $report .= "\n## Import notices\n\n";
            foreach ($notices as $number => $notice) { $report .= ($number + 1).'. '.$notice."\n"; }
        }
        $report .= "\n## Application work for the developer or AI agent\n\n"
            ."1. Run commonorm build. Edit concrete entities, queries, and repositories; generated bases are replaced on rebuild.\n"
            ."2. Port domain methods, lifecycle hooks, timestamps, validation, logging, and side effects from handwritten Propel classes.\n"
            ."3. Replace instance save/delete calls with typed repository calls. Replace TableMap enum values with entity constants.\n"
            ."4. Replace inverse collection getters with explicit child queries filtered by an authorized owner. No inverse compatibility collections are generated.\n"
            ."5. Move date formatting into templates, serializers, or controllers. Getters return immutable dates.\n"
            ."6. Check views, workers, exports, authorization, relationship deletion order, and existing cleanup queues.\n"
            ."7. Verify the imported physical schema before recording a Doctrine baseline. Keep the old migration history intact.\n"
            ."8. Test the native implementation against independently expected data and retained legacy behavior before cutting callers over.\n";
        Files::write($configuration->root.'/propel-import-report.md', $report);
        foreach ($notices as $notice) { $this->log->info($notice); }
        $this->log->info('Imported '.count($tables).' Propel tables and '.$columns.' columns.');
        return new ImportResult(count($tables), $columns, $enums);
    }

    /** Preserve MySQL foreign-key indexes that Propel adds when no existing leftmost prefix covers them.
     * Only single-column foreign keys are supported by this importer. A primary/unique/ordinary
     * index beginning with that column already supplies coverage and must not be duplicated.
     * @param DOMElement $table Original table definition.
     * @param DOMElement $entity Standard Doctrine entity receiving explicit index declarations.
     * @param list<string> $primaryColumns Primary-key columns in original order.
     * @return void
     * @throws InvalidArgumentException If an implicit index name conflicts with an explicit definition.
     */
    private function preserveMysqlIndexes(DOMElement $table, DOMElement $entity, array $primaryColumns): void
    {
        $covered = [];
        $indexNames = [];
        if ($primaryColumns !== []) { $covered[$primaryColumns[0]] = true; }
        foreach (Xml::children($table) as $child) {
            if ($child->localName === 'index' || $child->localName === 'unique') {
                $indexNames[$child->getAttribute('name')] = true;
                $columns = Xml::children($child, $child->localName === 'unique' ? 'unique-column' : 'index-column');
                if ($columns !== []) { $covered[$columns[0]->getAttribute('name')] = true; }
            }
        }
        $containers = Xml::children($entity, 'indexes');
        $container = $containers[0] ?? null;
        foreach (Xml::children($table, 'foreign-key') as $foreign) {
            $column = Xml::children($foreign, 'reference')[0]->getAttribute('local');
            if (!isset($covered[$column])) {
                $foreignName = $this->foreignKeyName($table, $foreign);
                // Propel substitutes at the last marker; an explicitly supplied name with no
                // marker uses position zero. Retain that legacy naming rule without loading Propel.
                $position = (int) strrpos($foreignName, self::FOREIGN_KEY_PREFIX);
                $name = substr_replace($foreignName, self::FOREIGN_INDEX_PREFIX, $position, strlen(self::FOREIGN_KEY_PREFIX));
                // Unique and ordinary indexes share one physical MySQL name space.
                if (isset($indexNames[$name])) { throw new InvalidArgumentException('Conflicting implicit foreign-key index '.$name.'.'); }
                $container ??= $this->element($entity, 'indexes');
                $this->element($container, 'index', ['name' => $name, 'columns' => $column]);
                $indexNames[$name] = true;
                $covered[$column] = true;
            }
        }
    }

    /** Resolve the explicit or stable Propel 2 MySQL constraint name from its original columns.
     * @param DOMElement $table Original owning table.
     * @param DOMElement $foreign Validated single-column foreign-key definition.
     * @return string Existing explicit name or Propel-compatible generated name.
     */
    private function foreignKeyName(DOMElement $table, DOMElement $foreign): string
    {
        if ($foreign->getAttribute('name') !== '') { return $foreign->getAttribute('name'); }
        $reference = Xml::children($foreign, 'reference')[0];
        $signature = '.'.$foreign->getAttribute('foreignTable').':'.$reference->getAttribute('local').':'.$reference->getAttribute('foreign');
        return $table->getAttribute('name').'_'.self::FOREIGN_KEY_PREFIX.substr(md5(strtolower($signature)), 0, self::FOREIGN_KEY_HASH_LENGTH);
    }

    /** Map normalized Propel types and supported numeric/temporal SQL declarations through DBAL types.
     * Explicit INT/BIGINT declarations select physical storage for logical INTEGER/BIGINT columns;
     * the selected DBAL type also determines the generated PHP scalar contract. Integer display widths
     * do not change integer storage size. FLOAT uses DBAL smallfloat so MySQL
     * retains single precision; DOUBLE/REAL retain their double-precision mapping unless explicitly
     * overridden to FLOAT. Explicit DATETIME/TIMESTAMP overrides select physical storage independently
     * of the logical temporal type. Unqualified logical TIMESTAMP remains provisional and is reported
     * by the import loop; it cannot prove historical storage. No type selection implies a default.
     * Unsupported modifiers and overrides across unrelated type families fail explicitly.
     * @param DOMElement $column Source column.
     * @param string $propelType Uppercase logical type, normalized once by the import loop.
     * @return string DBAL type for explicit storage or the reported logical translation, with its PHP representation.
     * @throws InvalidArgumentException If a type or SQL override has no supported translation.
     */
    private function columnType(DOMElement $column, string $propelType): string
    {
        $type = match ($propelType) {
            'VARCHAR', 'CHAR' => 'string', 'INTEGER' => 'integer', 'BIGINT' => 'bigint',
            'SMALLINT', 'ENUM' => 'smallint', 'TINYINT' => 'commonorm_tinyint',
            'LONGVARCHAR', 'CLOB' => 'text', 'DOUBLE', 'REAL' => 'float', 'FLOAT' => 'smallfloat',
            'DECIMAL', 'NUMERIC' => 'decimal', 'BOOLEAN' => 'boolean',
            'DATE' => 'date_immutable', 'TIME' => 'time_immutable',
            'TIMESTAMP' => TimestampType::NAME, 'DATETIME' => 'datetime_immutable',
            default => throw new InvalidArgumentException('Unsupported Propel type '.$propelType.'.'),
        };
        $sql = preg_replace('/\s+/', ' ', strtolower(trim($column->getAttribute('sqlType'))));
        if ($sql !== '') {
            if (preg_match('/^(int|bigint)(?:\s*\(\s*[0-9]+\s*\))?(?: unsigned)?$/D', $sql, $matches)) {
                if (!in_array($propelType, ['INTEGER', 'BIGINT'], true)) { throw new InvalidArgumentException('Unsupported Propel SQL type '.$sql.' for '.$propelType.'.'); }
                // Propel sqlType overrides storage; keeping the logical width would introduce schema drift.
                $type = $matches[1] === 'int' ? 'integer' : 'bigint';
            } elseif (in_array($sql, ['float', 'float unsigned'], true) && in_array($propelType, ['FLOAT', 'DOUBLE', 'REAL'], true)) {
                $type = 'smallfloat';
            } elseif (in_array($sql, ['datetime', 'timestamp'], true) && in_array($propelType, ['DATETIME', 'TIMESTAMP'], true)) {
                // Preserve supplied storage without copying unchecked SQL or adding implicit defaults.
                $type = $sql === 'datetime' ? 'datetime_immutable' : TimestampType::NAME;
            } else { throw new InvalidArgumentException('Unsupported Propel SQL type '.$sql.'.'); }
        }
        return $type;
    }

    /** Reject unhandled attributes and nested elements instead of losing source schema behavior.
     * @param DOMElement $element Source schema element.
     * @param list<string> $allowed Attributes translated by this importer.
     * @return void
     * @throws InvalidArgumentException If an unknown source attribute is present.
     */
    private function assertAttributes(DOMElement $element, array $allowed): void
    {
        foreach ($element->attributes as $attribute) {
            if (!in_array($attribute->name, $allowed, true)) {
                throw new InvalidArgumentException('Unsupported Propel '.$element->localName.' attribute '.$attribute->name.'.');
            }
        }
        $children = match ($element->localName) {
            'database' => ['table', 'vendor'], 'table' => ['column', 'foreign-key', 'index', 'unique', 'vendor'],
            'foreign-key' => ['reference'], 'index' => ['index-column', 'vendor'],
            'unique' => ['unique-column', 'vendor'], 'vendor' => ['parameter'],
            default => [],
        };
        foreach (Xml::children($element) as $child) {
            if (!in_array($child->localName, $children, true)) {
                throw new InvalidArgumentException('Unsupported Propel '.$element->localName.' child '.$child->localName.'.');
            }
        }
    }

    /** Read only supported MySQL vendor parameters.
     * @param DOMElement $vendor Vendor element.
     * @param list<string> $allowed Supported parameter names.
     * @return array<string, string> Vendor parameter map.
     * @throws InvalidArgumentException If the vendor or a parameter is unsupported.
     */
    private function vendorParameters(DOMElement $vendor, array $allowed): array
    {
        $this->assertAttributes($vendor, ['type']);
        if ($vendor->getAttribute('type') !== 'mysql') { throw new InvalidArgumentException('Unsupported Propel vendor.'); }
        $parameters = [];
        foreach (Xml::children($vendor) as $parameter) {
            $this->assertAttributes($parameter, ['name', 'value']);
            $name = $parameter->getAttribute('name');
            if ($parameter->localName !== 'parameter' || !in_array($name, $allowed, true)) { throw new InvalidArgumentException('Unsupported Propel vendor parameter '.$name.'.'); }
            $parameters[$name] = $parameter->getAttribute('value');
        }
        return $parameters;
    }

    /** Append a namespaced standard Doctrine element.
     * @param DOMElement $parent Destination parent.
     * @param string $name Standard local element name.
     * @param array<string, string> $attributes XML attribute payload.
     * @return DOMElement Newly appended element.
     */
    private function element(DOMElement $parent, string $name, array $attributes = []): DOMElement
    {
        $element = $parent->ownerDocument->createElementNS(Xml::XML_NAMESPACE, $name);
        foreach ($attributes as $key => $value) { $element->setAttribute($key, $value); }
        $parent->appendChild($element);
        return $element;
    }

    /** Append one scalar Doctrine option with safe XML text escaping.
     * @param DOMElement $parent Options parent.
     * @param string $name Option name.
     * @param string $value Exact scalar value.
     * @return void
     */
    private function option(DOMElement $parent, string $name, string $value): void
    {
        $option = $this->element($parent, 'option', ['name' => $name]);
        $option->appendChild($parent->ownerDocument->createTextNode($value));
    }
}
