<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Generation;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Mapping\Association;
use rizwanjiwan\commonorm\Mapping\Field;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Model;
use rizwanjiwan\commonorm\PrimaryKeyLookup;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use rizwanjiwan\commonorm\Types\TinyIntType;

/** Deterministic generation of explicit typed methods; editable concrete classes are created once. */
class Generator
{
    private readonly Configuration $configuration;
    private LoggerInterface $log;
    /** @var array<class-string, Model> Complete mapping catalog for relationship validation. */
    private array $models = [];

    /** Use project paths and its normal logger for build reporting.
     * @param Configuration $configuration Destination project.
     * @return void
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
        $this->log = $configuration->logger;
    }

    /** Validate and render the entire build, including its portable mapping summary, before writing.
     * @param bool $check Check generated output without writing files.
     * @return BuildResult Model count and differing paths.
     * @throws \Exception If mappings, relationships, generated syntax, or writes are invalid.
     */
    public function build(bool $check = false): BuildResult
    {
        $manifest = new MappingManifest($this->configuration);
        $fingerprint = $manifest->fingerprint();
        $this->models = (new MappingReader())->read($this->configuration);
        $generated = [];
        $editable = [];
        $root = $this->configuration->sourceDirectory;
        $namespace = $this->configuration->namespace;
        foreach ($this->models as $model) {
            $name = $model->shortName();
            $generated[$root.'/entities/base/'.$name.'Base.php'] = $this->entity($model);
            $generated[$root.'/query/base/'.$name.'QueryBase.php'] = $this->query($model);
            $generated[$root.'/query/child/'.$name.'ChildQuery.php'] = $this->childQuery($model);
            $generated[$root.'/query/related/'.$name.'RelatedQuery.php'] = $this->childQuery($model, true);
            $generated[$root.'/query/aggregate/'.$name.'AggregateQuery.php'] = $this->aggregateQuery($model);
            $generated[$root.'/repositories/base/'.$name.'RepositoryBase.php'] = $this->repository($model);
            foreach (['entities' => $name, 'query' => $name.'Query', 'repositories' => $name.'Repository'] as $directory => $class) {
                $editable[$root.'/'.$directory.'/'.$class.'.php'] = $this->header($namespace.'\\'.$directory, false)
                    .'/** Application behavior for '.$name.'. This file is preserved by commonorm build. */'."\n"
                    .'class '.$class.' extends base\\'.$class.'Base'."\n{\n}\n";
            }
        }
        foreach (['Comparison', 'SortDirection', 'JoinType'] as $enum) {
            $source = file_get_contents(dirname(__DIR__).'/'.$enum.'.php');
            $source = str_replace('namespace rizwanjiwan\\commonorm;', 'namespace '.$namespace.';', $source);
            $generated[$root.'/'.$enum.'.php'] = str_replace('declare(strict_types=1);', 'declare(strict_types=1);'."\n\n/** ".Files::MARKER.'; edit the mappings and rebuild. */', $source);
        }
        $generated[$root.'/EntityManagerFactoryBase.php'] = $this->header($namespace)
            .'/** Generated bootstrap extension point. Connection configuration remains application-owned. */'."\n"
            .'class EntityManagerFactoryBase extends \\rizwanjiwan\\commonorm\\Runtime\\EntityManagerFactory'."\n{\n}\n";
        $editable[$root.'/EntityManagerFactory.php'] = $this->header($namespace, false)
            .'/** Application factory customizations; inherited bootstrap uses standard Doctrine XML. */'."\n"
            .'class EntityManagerFactory extends EntityManagerFactoryBase'."\n{\n}\n";
        $registry = $this->header($namespace.'\\types')
            .'/** Generated enum registration for application or custom Doctrine CLI bootstrap. */'."\nclass TypeRegistry\n{\n"
            .'    /** Register schema-owned enum definitions through DBAL\'s existing type registry.'."\n"
            .'     * @return void'."\n"
            .'     * @throws \\LogicException If a type name already has a different definition.'."\n"
            .'     */'."\n    public static function register(): void\n    {\n";
        foreach ($this->models as $model) {
            foreach ($model->fields as $field) {
                if ($field->labels() !== []) {
                    $registry .= '        \\rizwanjiwan\\commonorm\\Types\\TypeRegistry::registerEnum(\\'.$model->class.'::'.$field->constantPrefix().'_TYPE, \\'.$model->class.'::'.$field->constantPrefix().'_VALUES);'."\n";
                }
            }
        }
        $registry .= "    }\n}\n";
        $generated[$root.'/types/TypeRegistry.php'] = $registry;
        // Publish the summary last, only after the matching generated bases and concrete files exist.
        $manifestContents = $manifest->render($this->models, $fingerprint);
        // Preflight all PHP syntax and destination ownership before writing the first file.
        foreach ($generated as $path => $contents) { Files::write($path, $contents, true, true); }
        Files::write($manifest->path(), $manifestContents, true, true);
        foreach ($editable as $path => $contents) { token_get_all($contents, TOKEN_PARSE); }
        $changed = [];
        foreach ($generated as $path => $contents) {
            if (Files::write($path, $contents, true, $check)) { $changed[] = $path; }
        }
        foreach ($editable as $path => $contents) {
            if (Files::write($path, $contents, false, $check)) { $changed[] = $path; }
        }
        if (Files::write($manifest->path(), $manifestContents, true, $check)) { $changed[] = $manifest->path(); }
        $this->log->info('Built '.count($this->models).' model definitions; '.count($changed).' files differ.');
        return new BuildResult(count($this->models), $changed);
    }

    /** Generate the core model data without putting manager state on each entity.
     * @param Model $model Concrete entity definition.
     * @return string Complete generated entity base.
     * @throws InvalidArgumentException If enum constants collide or a relationship is unsupported.
     */
    private function entity(Model $model): string
    {
        $name = $model->shortName();
        $namespace = $this->configuration->namespace;
        $code = $this->header($namespace.'\\entities\\base')
            .'/** Core data for '.$name.'; domain behavior belongs in the concrete entity. */'."\n"
            .'class '.$name.'Base implements \\rizwanjiwan\\commonorm\\EntityInterface'."\n{\n"
            .'    /** Physical table mapped by this model. */'."\n    public const string TABLE_NAME = ".var_export($model->table, true).";\n";
        foreach ($model->fields as $field) {
            $prefix = $field->constantPrefix();
            $method = ucfirst($field->name);
            $code .= '    /** Physical column for get'.$method.'()/set'.$method.'(). */'."\n    public const string COL_".$prefix.' = '.var_export($field->column, true).";\n";
            if ($field->labels() !== []) {
                $constants = [];
                foreach ($field->labels() as $label) {
                    $constant = $prefix.'_'.strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', $label));
                    if (in_array($constant, $constants, true) || in_array($constant, [$prefix.'_VALUES', $prefix.'_TYPE'], true)) { throw new InvalidArgumentException('Enum constant collision in '.$model->class.'.'.$field->name.'.'); }
                    $constants[] = $constant;
                    $code .= '    /** Value for '.$field->column.'; accepted by set'.$method.'(). See '.$prefix.'_VALUES. */'."\n    public const string ".$constant.' = '.var_export($label, true).";\n";
                }
                $references = [];
                foreach ($constants as $constant) { $references[] = 'self::'.$constant; }
                $code .= '    /** Ordered values for '.$field->column.'; get'.$method.'()/set'.$method.'() expose these labels. */'."\n    public const array ".$prefix.'_VALUES = ['.implode(', ', $references)."];\n"
                    .'    /** DBAL conversion identifier for '.$field->column.' and its '.$prefix.'_VALUES. */'."\n    public const string ".$prefix.'_TYPE = '.var_export($field->type, true).";\n";
            }
        }
        foreach ($model->associations as $association) {
            $code .= '    /** Physical foreign-key column exposed by get'.ucfirst($association->scalarName).'(). */'."\n    public const string COL_".strtoupper($association->column).' = '.var_export($association->column, true).";\n";
        }
        foreach ($model->fields as $field) {
            $type = $field->phpType();
            $default = $this->defaultValue($field);
            $code .= '    /** Current '.$field->column.' value; SQL constraints are enforced when persisted. */'."\n    protected ".$type.'|null $'.$field->name.' = '.var_export($default, true).";\n";
        }
        foreach ($model->associations as $association) {
            $this->targetField($association);
            $code .= '    /** Owning association backed by '.$association->column.'. */'."\n    protected ?\\".$association->target.' $'.$association->name." = null;\n";
        }
        foreach ($model->fields as $field) {
            $type = $field->phpType().'|null';
            $method = ucfirst($field->name);
            $see = $field->labels() === [] ? '' : '     * @see self::'.$field->constantPrefix()."_VALUES Accepted labels in storage order.\n";
            $code .= '    /** Read '.$field->column.'.'."\n     * @return ".$type.' Current value; null also represents an uninitialized required field.'."\n".$see."     */\n"
                .'    public function get'.$method.'(): '.$type."\n    {\n        return \$this->".$field->name.";\n    }\n"
                .'    /** Assign '.$field->column.'; persistence remains an explicit repository operation.'."\n     * @param ".$type.' $value New value.'."\n     * @return static This model.\n".$see;
            if ($field->labels() !== []) { $code .= '     * @throws \\InvalidArgumentException If the enum label is not accepted.'."\n"; }
            $code .= "     */\n    public function set".$method.'('.$type.' $value): static'."\n    {\n        \$this->".$field->name.' = '
                .($field->labels() === [] ? '$value' : '\\rizwanjiwan\\commonorm\\Types\\OrdinalEnumType::validateLabel($value, self::'.$field->constantPrefix().'_VALUES)').";\n        return \$this;\n    }\n";
        }
        foreach ($model->associations as $association) {
            $field = $this->targetField($association);
            $method = ucfirst($association->name);
            $scalarMethod = ucfirst($association->scalarName);
            $targetGetter = 'get'.ucfirst($field->name);
            $type = $field->phpType().'|null';
            $code .= '    /** Read the associated concrete model.'."\n     * @return \\".$association->target.'|null Related model.'."\n     */\n"
                .'    public function get'.$method.'(): ?\\'.$association->target."\n    {\n        return \$this->".$association->name.";\n    }\n"
                .'    /** Associate an already-authorized model.'."\n     * @param \\".$association->target.'|null $value Related model.'."\n     * @return static This model.\n     */\n"
                .'    public function set'.$method.'(?\\'.$association->target.' $value): static'."\n    {\n        \$this->".$association->name." = \$value;\n        return \$this;\n    }\n"
                .'    /** Read '.$association->column.' from its owning association.'."\n     * @return ".$type.' Related identifier.'."\n     */\n"
                .'    public function get'.$scalarMethod.'(): '.$type."\n    {\n        return \$this->".$association->name.'?->'.$targetGetter."();\n    }\n"
                .'    /** Associate an identifier that the caller has already authorized. Derived identifiers load an existing row.'."\n     * @param ".$type.' $value Related identifier, or null. Ordinary references remain lazy.'."\n     * @return static This model.\n     * @throws \\Doctrine\\ORM\\EntityNotFoundException If an association-based identifier lookup returns no row.\n     * @throws \\Exception If a request manager, mapping, or Doctrine reference cannot be resolved.\n     */\n"
                .'    public function set'.$scalarMethod.'('.$type.' $value): static'."\n    {\n        \$this->".$association->name.' = \\rizwanjiwan\\commonorm\\Runtime\\Scope::reference(\\'.$association->target."::class, \$value);\n        return \$this;\n    }\n";
        }
        $repository = '\\'.$namespace.'\\repositories\\'.$name.'Repository';
        $code .= '    /** Resolve the concrete repository from Doctrine\'s own cache.'."\n     * @param \\Doctrine\\ORM\\EntityManagerInterface|null \$entityManager Explicit scope or the bound request manager.\n     * @return ".$repository.' Model repository.'."\n     * @throws \\Exception If manager setup or repository mapping fails.\n     */\n"
            .'    public static function getRepository(?\\Doctrine\\ORM\\EntityManagerInterface $entityManager = null): '.$repository."\n    {\n        return (\$entityManager ?? \\rizwanjiwan\\commonorm\\Runtime\\Scope::manager())->getRepository(\\".$model->class."::class);\n    }\n}\n";
        return $code;
    }

    /** Generate alias-aware column methods, relationship joins, and typed child-scope entry points.
     * @param Model $model Model being queried.
     * @return string Complete generated query base.
     * @throws InvalidArgumentException If a relationship points to an unsupported identifier or generated names collide.
     */
    private function query(Model $model): string
    {
        $namespace = $this->configuration->namespace;
        $name = $model->shortName();
        $code = $this->header($namespace.'\\query\\base')
            .'use '.$namespace.'\\Comparison;'."\n".'use '.$namespace.'\\SortDirection;'."\n".'use '.$namespace.'\\JoinType;'."\n\n"
            .'/** Explicit typed query methods for '.$name.'.'."\n * Inherits exists(): one scalar SELECT without loading entities or changing this query.\n * Inherits iterate(): single-pass models from one SELECT; driver buffering and manager tracking remain caller-owned.\n * Inherits batches(): bounded keyset SELECTs without COUNT/OFFSET; clear a dedicated manager between batches.\n * Related use...Query() methods return generated child subtypes; select a mode and end() before parent execution.\n * Inherits deleteBulk(): limited identifier-only deletion; requires empty or explicitly accepted stale managed state.\n * Bulk deletion bypasses ORM events, removal cascades, and implicit version checks.\n * @extends \\rizwanjiwan\\commonorm\\Query\\Query<\\".$model->class.">\n */\n"
            .'class '.$name.'QueryBase extends \\rizwanjiwan\\commonorm\\Query\\Query'."\n{\n"
            .'    /** Declare the concrete mapped entity.'."\n     * @return class-string<\\".$model->class."> Entity class.\n     */\n"
            .'    protected static function modelClass(): string'."\n    {\n        return \\".$model->class."::class;\n    }\n";
        $aggregate = '\\'.$namespace.'\\query\\aggregate\\'.$name.'AggregateQuery';
        $code .= '    /** Start a scalar report from an independent snapshot of these complete filters.'."\n"
            .'     * Apply entity filters before aggregate(); report grouping, ordering, and limits belong to the returned builder.'."\n"
            .'     * @return '.$aggregate.' Typed report builder; the source query stays unchanged.'."\n"
            .'     * @throws \\LogicException If scopes, joins, selections, or query shape are unsupported.'."\n"
            .'     * @throws \\Exception If mapped metadata cannot be loaded.'."\n"
            .'     */'."\n"
            .'    public function aggregate(): '.$aggregate."\n    {\n        return new ".$aggregate."(\$this->entityManager, \$this->aggregateBuilder());\n    }\n";
        $methods = [];
        foreach ($model->fields as $field) { $code .= $this->queryField($field, '$this->rootAlias.'.var_export('.'.$field->name, true)); }
        foreach ($model->associations as $association) {
            $target = $this->targetField($association);
            $field = new Field($association->scalarName, $association->column, $target->type, $association->nullable);
            $code .= $this->queryField($field, "'IDENTITY('.\$this->rootAlias.".var_export('.'.$association->name.')', true));
            $method = ucfirst($association->name);
            $targetName = $this->models[$association->target]->shortName();
            $scopeClass = '\\'.$namespace.'\\query\\related\\'.$targetName.'RelatedQuery';
            $scopeMethod = 'use'.$method.'Query';
            if (isset($methods[strtolower($scopeMethod)])) { throw new InvalidArgumentException('Owning query method collision in '.$model->class.'.'.$scopeMethod.'.'); }
            $methods[strtolower($scopeMethod)] = true;
            $code .= '    /** Join '.$association->name.'; optional fetching hydrates it to avoid per-row reads.'."\n"
                .'     * @param bool $fetch Whether to select the complete related entity.'."\n"
                .'     * @param JoinType|null $type Explicit join type, or NULL to reuse an existing type/default to LEFT.'."\n"
                .'     * @param string|null $alias Developer-owned alias, or NULL for the generated relationship-role alias.'."\n"
                .'     * @return static This query.'."\n"
                .'     * @throws \\LogicException If scope state, aliases, join types, or conditional fetching conflict.'."\n"
                .'     * @throws \\Exception If association metadata cannot be loaded.'."\n     */\n"
                .'    public function join'.$method.'(bool $fetch = false, ?JoinType $type = null, ?string $alias = null): static'."\n    {\n"
                .'        $this->joinAssociation('.var_export($association->name, true).', $fetch, $type, $alias);'."\n        return \$this;\n    }\n"
                .'    /** Open a typed scope following the owning '.$association->name.' relationship.'."\n"
                .'     * Choose asExists()/asNotExists()/asInnerJoin()/asLeftJoin() before filters; close with end().'."\n"
                .'     * @param string|null $alias Optional developer-owned alias for join modes.'."\n"
                .'     * @return '.$scopeClass.' Fresh scope inheriting concrete '.$targetName.'Query methods.'."\n"
                .'     * @throws \\LogicException If another scope is unfinished or the target constructor changes its query.'."\n     */\n"
                .'    public function '.$scopeMethod.'(?string $alias = null): '.$scopeClass."\n    {\n"
                .'        $this->assertMutable();'."\n"
                .'        $scope = new '.$scopeClass.'($this->entityManager);'."\n"
                .'        $this->beginChildQuery($scope, '.var_export($association->name, true).", '', true, \$alias);\n        return \$scope;\n    }\n"
                .'    /** Filter through an authorized related model.'."\n     * @param \\".$association->target.'|null $value Related model.'."\n     * @return static This query.\n     * @throws \\InvalidArgumentException If a non-null related model has no identifier.\n     */\n"
                .'    public function filterBy'.$method.'(?\\'.$association->target.' $value): static'."\n    {\n        \$id = \$value?->get".ucfirst($target->name)."();\n        if (\$value !== null && \$id === null) {\n            throw new \\InvalidArgumentException('Related filters require a persisted identifier.');\n        }\n        return \$this->filterBy".ucfirst($association->scalarName)."(\$id);\n    }\n";
        }
        $owningMethods = $methods;
        $parentIdentifier = '';
        foreach ($model->fields as $field) {
            if ($field->identifier) { $parentIdentifier = '$this->rootAlias.'.var_export('.'.$field->name, true); }
        }
        foreach ($model->associations as $association) {
            if ($association->identifier) { $parentIdentifier = "'IDENTITY('.\$this->rootAlias.".var_export('.'.$association->name.')', true); }
        }
        foreach ($this->models as $child) {
            $associations = [];
            foreach ($child->associations as $association) {
                if ($association->target === $model->class) { $associations[] = $association; }
            }
            foreach ($associations as $association) {
                $simple = 'use'.$child->shortName().'Query';
                $method = 'use'.$child->shortName().(count($associations) > 1 || isset($owningMethods[strtolower($simple)]) ? 'Via'.ucfirst($association->name) : '').'Query';
                if (isset($methods[strtolower($method)])) { throw new InvalidArgumentException('Child query method collision in '.$model->class.'.'.$method.'.'); }
                $methods[strtolower($method)] = true;
                $childClass = '\\'.$namespace.'\\query\\child\\'.$child->shortName().'ChildQuery';
                $code .= '    /** Open '.$child->shortName().' predicates correlated through its '.$association->name.' association.'."\n"
                    .'     * Select asExists() or asNotExists(), add child filters, then call end(); no SQL runs here.'."\n"
                    .'     * @return '.$childClass.' New child scope inheriting the concrete application query.'."\n"
                    .'     * @throws \\LogicException If another child is unfinished or its constructor changes the query.'."\n"
                    .'     */'."\n"
                    .'    public function '.$method.'(): '.$childClass."\n    {\n"
                    .'        $this->assertMutable();'."\n"
                    .'        $child = new '.$childClass."(\$this->entityManager);\n"
                    .'        $this->beginChildQuery($child, '.var_export($association->name, true).', '.$parentIdentifier.");\n        return \$child;\n    }\n";
            }
        }
        return $code."}\n";
    }

    /** Generate explicit grouping, aggregate, HAVING, and ordering methods for one model.
     * Field types determine supported operations and output contracts. Generated reports remain
     * separate from entity queries so reads cannot unexpectedly return rows in place of entities.
     * @param Model $model Mapped model whose root scalar fields are available to reports.
     * @return string Complete owned aggregate-query source.
     * @throws InvalidArgumentException If a relationship target or a generated method name is ambiguous.
     */
    private function aggregateQuery(Model $model): string
    {
        $namespace = $this->configuration->namespace;
        $code = $this->header($namespace.'\\query\\aggregate')
            .'use '.$namespace.'\\Comparison;'."\n".'use '.$namespace.'\\SortDirection;'."\n\n"
            .'/** Named scalar reports for '.$model->shortName().'; obtain through its concrete query aggregate() method. */'."\n"
            .'class '.$model->shortName().'AggregateQuery extends \\rizwanjiwan\\commonorm\\Query\\AggregateQuery'."\n{\n"
            .'    /** Order completed groups by SQL row count.'."\n"
            .'     * @param SortDirection $direction Closed project sort direction.'."\n"
            .'     * @return static This report query.'."\n     */\n"
            .'    public function orderByCountRows(SortDirection $direction = SortDirection::ASC): static'."\n    {\n"
            .'        $this->orderValue(self::ROW_COUNT_EXPRESSION, $direction->value);'."\n        return \$this;\n    }\n";
        foreach ($model->fields as $field) {
            $code .= $this->aggregateField($field, 'e.'.$field->name, 'e.'.$field->name);
        }
        foreach ($model->associations as $association) {
            $target = $this->targetField($association);
            $field = new Field($association->scalarName, $association->column, $target->type, $association->nullable,
                options: $target->options);
            $code .= $this->aggregateField($field, 'IDENTITY(e.'.$association->name.')', 'e.'.$association->name);
        }
        // Inspect only methods actually emitted for these types. Reserving unsupported operations
        // would reject valid schemas, such as a text amount beside a separate sumAmount column.
        preg_match_all('/public function ([A-Za-z_][A-Za-z0-9_]*)\(/', $code, $matches);
        $methods = ['countrows', 'havingcountrows'];
        foreach ($matches[1] as $method) {
            $name = strtolower($method);
            if (in_array($name, $methods, true)) { throw new InvalidArgumentException('Aggregate query method collision in '.$model->class.'.'.$method.'.'); }
            $methods[] = $name;
        }
        return $code."}\n";
    }

    /** Render typed scalar report operations using only generated DQL expressions.
     * Exact SUM/AVG outputs use decimal strings; floating input retains its floating-point contract.
     * GROUP/MIN/MAX retain mapped conversions, including enum ordinals and immutable dates.
     * JSON/array values supply a non-null count only; portable grouping and ordering are not generated.
     * @param Field $field Mapped scalar or owning foreign-key field.
     * @param string $expression Scalar SELECT expression for this field.
     * @param string $groupExpression Mapped GROUP BY path, which differs for association identifiers.
     * @return string Complete methods for this field.
     */
    private function aggregateField(Field $field, string $expression, string $groupExpression): string
    {
        $method = ucfirst($field->name);
        $path = var_export($expression, true);
        $group = var_export($groupExpression, true);
        $type = var_export($field->type, true);
        $php = var_export(ltrim($field->phpType(), '\\'), true);
        $nullable = $field->nullable ? 'true' : 'false';
        $comparable = $field->phpType() !== 'array';
        $numeric = $field->labels() === [] && in_array($field->type, [Types::INTEGER, Types::SMALLINT, TinyIntType::NAME,
            Types::BIGINT, Types::DECIMAL, Types::FLOAT, Types::SMALLFLOAT], true);
        $floating = in_array($field->type, [Types::FLOAT, Types::SMALLFLOAT], true);
        $code = '';
        if ($comparable) {
            $code .= '    /** Select and group '.$field->column.'; NULL remains its own group when mapped nullable.'."\n"
                .'     * @param string $alias DTO parameter for this grouping key.'."\n"
                .'     * @return static This report query.'."\n"
                .'     * @throws \\InvalidArgumentException If the alias or field is already selected.'."\n     */\n"
                .'    public function groupBy'.$method.'(string $alias = '.var_export($field->name, true).'): static'."\n    {\n"
                .'        $this->groupField(new \\rizwanjiwan\\commonorm\\Query\\AggregateSelection('.$path.', $alias, '.$type.', '.$php.', '.$nullable.', false), '.$group.');'."\n        return \$this;\n    }\n"
                .'    /** Order by grouped '.$field->column.'; findAs() rejects ungrouped field ordering.'."\n"
                .'     * @param SortDirection $direction Closed sort direction.'."\n".'     * @return static This report query.'."\n     */\n"
                .'    public function orderBy'.$method.'(SortDirection $direction = SortDirection::ASC): static'."\n    {\n"
                .'        $this->orderValue('.$path.', $direction->value, '.$group.');'."\n        return \$this;\n    }\n";
        }
        foreach (['sum' => 'SUM', 'avg' => 'AVG', 'min' => 'MIN', 'max' => 'MAX', 'count' => 'COUNT', 'countDistinct' => 'COUNT'] as $prefix => $function) {
            $supported = match ($prefix) {
                'sum', 'avg' => $numeric,
                'min', 'max', 'countDistinct' => $comparable,
                default => true,
            };
            if ($supported) {
                $count = $function === 'COUNT';
                $arithmetic = $prefix === 'sum' || $prefix === 'avg';
                $resultType = $count ? Types::INTEGER : ($arithmetic ? ($floating ? Types::FLOAT : Types::DECIMAL) : $field->type);
                $resultPhp = $count ? 'int' : ($arithmetic ? ($floating ? 'float' : 'string') : ltrim($field->phpType(), '\\'));
                $input = $resultPhp === 'DateTimeImmutable' ? '\\DateTimeImmutable' : $resultPhp;
                $resultTypeCode = var_export($resultType, true);
                $aggregate = var_export($function.'('.($prefix === 'countDistinct' ? 'DISTINCT ' : '').$expression.')', true);
                $description = $function.' of '.$field->column.'; '.($count ? 'ignores NULL inputs and returns zero for empty input.'
                    : 'ungrouped empty input returns NULL; output is '.$resultPhp.'.');
                $code .= '    /** Select '.$description."\n"
                    .'     * @param string $alias Matching DTO constructor parameter.'."\n".'     * @return static This report query.'."\n"
                    .'     * @throws \\InvalidArgumentException If the alias is invalid or duplicated.'."\n     */\n"
                    .'    public function '.$prefix.$method.'(string $alias): static'."\n    {\n"
                    .'        $this->selectValue(new \\rizwanjiwan\\commonorm\\Query\\AggregateSelection('.$aggregate.', $alias, '.$resultTypeCode.', '.var_export($resultPhp, true).', '
                    .($count ? 'false, false' : $nullable.', true').'));'."\n        return \$this;\n    }\n"
                    .'    /** Filter completed groups by '.$description."\n"
                    .'     * @param '.$input.'|null $value Typed aggregate threshold or NULL.'."\n"
                    .'     * @param Comparison $comparison Equality, ordering, or null comparison.'."\n".'     * @return static This report query.'."\n"
                    .'     * @throws \\InvalidArgumentException If the comparison/value combination is invalid.'."\n     */\n"
                    .'    public function having'.ucfirst($prefix).$method.'('.$input.'|null $value, Comparison $comparison = Comparison::EQUAL): static'."\n    {\n"
                    .'        $this->havingValue('.$aggregate.', $value, $comparison, '.$resultTypeCode.');'."\n        return \$this;\n    }\n"
                    .'    /** Order groups by '.$description."\n"
                    .'     * @param SortDirection $direction Closed sort direction.'."\n".'     * @return static This report query.'."\n     */\n"
                    .'    public function orderBy'.ucfirst($prefix).$method.'(SortDirection $direction = SortDirection::ASC): static'."\n    {\n"
                    .'        $this->orderValue('.$aggregate.', $direction->value);'."\n        return \$this;\n    }\n";
            }
        }
        return $code;
    }

    /** Generate related-only operations on a subtype of the application's concrete entity query.
     * Keeping these three public methods here preserves the ordinary query API while allowing
     * generated filters and alias-aware application methods to compose inside the child scope.
     * @param Model $model Entity whose concrete query is extended.
     * @param bool $owning Whether this subtype also supports following an owning association as a join.
     * @return string Replaceable generated relationship query source with complete public contracts.
     */
    private function childQuery(Model $model, bool $owning = false): string
    {
        $namespace = $this->configuration->namespace;
        $name = $model->shortName();
        $class = $name.($owning ? 'RelatedQuery' : 'ChildQuery');
        $code = $this->header($namespace.'\\query\\'.($owning ? 'related' : 'child'))
            .'/** Relationship scope for '.$name.'; obtain it through a parent use...Query() method.'."\n"
            .' * Inherits generated filters and concrete application methods. No terminal read/write operation is allowed.'."\n"
            .' * Select a SQL mode explicitly, then end() once to attach this scope to its parent.'."\n */\n"
            .'class '.$class.' extends \\'.$namespace.'\\query\\'.$name.'Query'."\n{\n"
            .'    /** Require a matching related row; select owning modes before adding filters.'."\n"
            .'     * @return static This open relationship scope.'."\n"
            .'     * @throws \\LogicException If mode timing, scope direction, or completion state is invalid.'."\n"
            .'     */'."\n    public function asExists(): static\n    {\n        \$this->setRelatedMode(\\rizwanjiwan\\commonorm\\Query\\RelatedQueryMode::EXISTS);\n        return \$this;\n    }\n"
            .'    /** Require no matching related row, including an absent owning relationship.'."\n"
            .'     * @return static This open relationship scope; choose owning modes before filters.'."\n"
            .'     * @throws \\LogicException If mode timing, scope direction, or completion state is invalid.'."\n"
            .'     */'."\n    public function asNotExists(): static\n    {\n        \$this->setRelatedMode(\\rizwanjiwan\\commonorm\\Query\\RelatedQueryMode::NOT_EXISTS);\n        return \$this;\n    }\n";
        if ($owning) {
            foreach (['asInnerJoin' => 'INNER_JOIN', 'asLeftJoin' => 'LEFT_JOIN'] as $method => $mode) {
                $code .= '    /** Follow this owning relationship with a '.$mode.'; choose before adding filters.'."\n"
                    .'     * @param bool $fetch Whether to hydrate this target; nested fetching also requires fetched ancestors.'."\n"
                    .'     * @return static This open owning relationship scope.'."\n"
                    .'     * @throws \\LogicException If aliases, join types, mode timing, or fetch ancestry conflict.'."\n"
                    .'     * @throws \\Exception If association metadata cannot be loaded.'."\n     */\n"
                    .'    public function '.$method.'(bool $fetch = false): static'."\n    {\n"
                    .'        $this->setRelatedMode(\\rizwanjiwan\\commonorm\\Query\\RelatedQueryMode::'.$mode.', $fetch);'."\n        return \$this;\n    }\n";
            }
            $code .= '    /** Place local predicates in this nonfetching join\'s ON condition rather than WHERE.'."\n"
                .'     * @return static This open scope; choose placement before adding filters.'."\n"
                .'     * @throws \\LogicException If mode, timing, fetching, parent groups, or eager mapping is incompatible.'."\n"
                .'     * @throws \\Exception If the owning association metadata cannot be loaded.'."\n     */\n"
                .'    public function asJoinCondition(): static'."\n    {\n        \$this->setJoinConditionMode();\n        return \$this;\n    }\n";
        }
        $code .= '    /** Attach the completed scope and typed bindings to the parent without executing SQL.'."\n"
            .'     * @return void Continue filtering or executing the retained parent query.'."\n"
            .'     * @throws \\LogicException If the mode is missing, a scope is unfinished/closed, or its shape/ownership is unsupported.'."\n"
            .'     * @throws \\Exception If relationship metadata cannot be resolved.'."\n"
            .'     */'."\n    public function end(): void\n    {\n        \$this->finishChildQuery();\n    }\n"
            .'    /** Forbid executing or cloning this subtype, including standalone construction without a parent.'."\n"
            .'     * @return void Never returns; only the completed parent may execute or clone.'."\n"
            .'     * @throws \\LogicException Always; this subtype only builds related-record predicates.'."\n"
            .'     */'."\n    protected function assertGroupComplete(): void\n    {\n"
            ."        throw new \\LogicException('Execute or clone the parent after end(); child query scopes cannot execute or clone.');\n    }\n}\n";
        return $code;
    }

    /** Render the two explicit query operations for one scalar expression.
     * @param Field $field Public scalar contract.
     * @param string $expression PHP source rendering an alias-aware DQL field or IDENTITY expression.
     * @return string Filter and order method source.
     */
    private function queryField(Field $field, string $expression): string
    {
        $method = ucfirst($field->name);
        $scalar = $field->phpType();
        $type = $scalar === 'array' ? 'array|null' : $scalar.'|array|null';
        $validation = match ($scalar) {
            'int' => 'is_int($item)', 'int|string' => '(is_int($item) || is_string($item))',
            'float' => '(is_float($item) || is_int($item))', 'bool' => 'is_bool($item)',
            'string' => 'is_string($item)', '\\DateTimeImmutable' => '$item instanceof \\DateTimeImmutable',
            default => 'true',
        };
        $listCheck = $scalar === 'array' ? '' : "        if (is_array(\$value)) {\n            foreach (\$value as \$item) {\n                if (!(".$validation.")) {\n                    throw new \\InvalidArgumentException('Invalid list value for ".$field->column.".');\n                }\n            }\n        }\n";
        return '    /** Add a bound comparison for '.$field->column.' immediately.'."\n     * @param ".$scalar.'|list<'.$scalar.'>|null $value Scalar, homogeneous IN/NOT_IN list, or null.'."\n     * @param Comparison \$comparison Closed comparison operator.\n     * @return static This query.\n     * @throws \\InvalidArgumentException If values do not match the comparison.\n     * @throws \\LogicException If a child is closed or another child scope is unfinished.\n     */\n"
            .'    public function filterBy'.$method.'('.$type.' $value, Comparison $comparison = Comparison::EQUAL): static'."\n    {\n".$listCheck.'        $this->addFilter('.$expression.', $value, $comparison, '.var_export($field->type, true).");\n        return \$this;\n    }\n"
            .'    /** Add ordering by '.$field->column.'; later order methods add tie-breakers.'."\n     * @param SortDirection \$direction Closed sort direction.\n     * @return static This query; child predicates reject ordering at end().\n     * @throws \\LogicException If a child is closed or another child scope is unfinished.\n     */\n"
            .'    public function orderBy'.$method.'(SortDirection $direction = SortDirection::ASC): static'."\n    {\n        \$this->assertMutable();\n        \$this->query->addOrderBy(".$expression.", \$direction->value);\n        return \$this;\n    }\n";
    }

    /** Generate typed queries, primary-key/child lookups, and native MySQL/SQLite composite-generated-key inserts.
     * Single scalar or association-derived identifiers use Doctrine's managed-entity lookup.
     * Composite identifiers have no findPk() method because every key component is required.
     * Batch lookups accept only supported primitive single keys; other shapes reject findPks() explicitly.
     * Each owning relationship supplies a complete child batch or explicitly rejects its owner-key type.
     * Deferred persistence rejects a missing native composite component before scheduling any work.
     * A fresh model is inserted through the owning manager's connection because ORM cannot generate
     * part of a composite identifier. Schema preparation supplies the native identity column.
     * @param Model $model Mapped model.
     * @return string Concrete repository base source.
     * @throws InvalidArgumentException If an identifier's scalar type or association target is unsupported.
     */
    private function repository(Model $model): string
    {
        $namespace = $this->configuration->namespace;
        $name = $model->shortName();
        $queryClass = '\\'.$namespace.'\\query\\'.$name.'Query';
        $code = $this->header($namespace.'\\repositories\\base')
            .'/** Typed persistence for '.$name.'.'."\n * save() writes immediately; persist() defers supported ORM writes until the owning manager flushes.\n * @extends \\rizwanjiwan\\commonorm\\Repository<\\".$model->class.">\n */\n"
            .'class '.$name.'RepositoryBase extends \\rizwanjiwan\\commonorm\\Repository'."\n{\n"
            .'    /** Start a new concrete query using this repository\'s manager.'."\n     * @return ".$queryClass." Independent query.\n     */\n"
            .'    public function query(): '.$queryClass."\n    {\n        return new ".$queryClass."(\$this->entityManager);\n    }\n";
        $ids = 0;
        $identifier = null;
        $identifierExpression = '';
        $generated = null;
        foreach ($model->fields as $field) {
            if ($field->identifier) { $ids++; $identifier = $field; $identifierExpression = 'e.'.$field->name; }
            if ($field->generated) { $generated = $field; }
        }
        foreach ($model->associations as $association) {
            if ($association->identifier) {
                $ids++;
                $identifier = $this->targetField($association);
                $identifierExpression = 'IDENTITY(e.'.$association->name.')';
            }
        }
        if ($ids === 1 && $identifier !== null) {
            $type = $identifier->phpType();
            $code .= '    /** Find by the complete primary key using this repository\'s manager.'."\n"
                .'     * Reuses managed instances and their unflushed state. This lookup does not apply'."\n"
                .'     * query predicates, flush pending writes, or refresh an already managed model.'."\n"
                .'     * @param '.$type.' $id Complete primary key; derived identifiers use the root scalar value.'."\n"
                .'     * @return \\'.$model->class.'|null Managed model, or null when no row is found.'."\n"
                .'     * @throws \\TypeError If the identifier does not match the generated PHP type.'."\n"
                .'     * @throws \\Exception If Doctrine cannot resolve the mapping or execute the lookup.'."\n"
                .'     */'."\n"
                .'    public function findPk('.$type.' $id): ?\\'.$model->class."\n    {\n        return parent::find(\$id);\n    }\n";
        }
        if ($ids === 1 && $identifier !== null && $identifier->labels() === [] && in_array($identifier->type, PrimaryKeyLookup::SUPPORTED_TYPES, true)) {
            $code .= '    /** Fetch complete primary keys as stable, request-local lookup membership.'."\n"
                .'     * Deduplicates in first-request order; empty input executes no SQL. Reads at most 900'."\n"
                .'     * keys per SELECT, plus a bounded collation check for unresolved text beside found rows.'."\n"
                .'     * Reuses managed objects without flushing or refreshing; pending inserts remain absent.'."\n"
                .'     * Later inserts require a new lookup. Result reads execute no SQL.'."\n"
                .'     * @param list<'.$identifier->phpType().'> $ids Complete keys; derived IDs use their root scalar value.'."\n"
                .'     * @return \\rizwanjiwan\\commonorm\\PrimaryKeyLookup<'.$identifier->phpType().', \\'.$model->class.'> Requested/found/missing membership in request order.'."\n"
                .'     * @throws \\InvalidArgumentException If IDs are invalid or text keys do not use their stored spelling.'."\n"
                .'     * @throws \\Exception If mapping, conversion, execution, or hydration fails.'."\n"
                .'     */'."\n"
                .'    public function findPks(array $ids): \\rizwanjiwan\\commonorm\\PrimaryKeyLookup'."\n    {\n"
                .'        return $this->findPrimaryKeys($ids, '.var_export($identifierExpression, true).', '.var_export($identifier->type, true).");\n    }\n";
        } else {
            $code .= '    /** Reject batch lookups without a supported single primitive primary key.'."\n"
                .'     * @param array<mixed> $ids Unsupported batch request; never matched as a partial key.'."\n"
                .'     * @return \\rizwanjiwan\\commonorm\\PrimaryKeyLookup<int|string, \\'.$model->class.'> Never returned for this mapping.'."\n"
                .'     * @throws \\LogicException Always; use inherited find() with the complete identifier instead.'."\n"
                .'     */'."\n"
                .'    public function findPks(array $ids): \\rizwanjiwan\\commonorm\\PrimaryKeyLookup'."\n    {\n"
                ."        throw new \\LogicException('findPks() requires a supported single integer/string primary key; use find() with the complete identifier for this model.');\n    }\n";
        }
        foreach ($model->associations as $association) {
            $ownerKey = $this->targetField($association);
            $method = 'findBy'.ucfirst($association->scalarName).'s';
            if ($ownerKey->labels() === [] && in_array($ownerKey->type, PrimaryKeyLookup::SUPPORTED_TYPES, true)) {
                $code .= '    /** Fetch complete child lists grouped by '.$association->name.' owner keys.'."\n"
                    .'     * Deduplicates keys in first-request order; empty input executes no SQL. Selects at most'."\n"
                    .'     * 900 keys per chunk, plus a bounded collation check for partially matched text chunks.'."\n"
                    .'     * Children follow their complete primary key ascending. Result reads execute no SQL.'."\n"
                    .'     * Reuses managed objects without flushing or refreshing. Does not initialize parent collections.'."\n"
                    .'     * Empty lists do not prove owner existence. Keep authorization and domain defaults in the application.'."\n"
                    .'     * @param list<'.$ownerKey->phpType().'> $ids Complete owner keys; derived IDs use their root scalar value.'."\n"
                    .'     * @return \\rizwanjiwan\\commonorm\\ChildLookup<'.$ownerKey->phpType().', \\'.$model->class.'> Complete child lists, including requested empty owners.'."\n"
                    .'     * @throws \\InvalidArgumentException If IDs are invalid or text keys do not use their stored spelling.'."\n"
                    .'     * @throws \\Exception If mapping, conversion, execution, or hydration fails.'."\n"
                    .'     */'."\n"
                    .'    public function '.$method.'(array $ids): \\rizwanjiwan\\commonorm\\ChildLookup'."\n    {\n"
                    .'        return $this->findChildrenByOwnerKeys($ids, '.var_export('IDENTITY(e.'.$association->name.')', true).', '.var_export($ownerKey->type, true).");\n    }\n";
            } else {
                $code .= '    /** Reject child batches without a supported primitive owner key.'."\n"
                    .'     * @param array<mixed> $ids Unsupported owner batch request.'."\n"
                    .'     * @return \\rizwanjiwan\\commonorm\\ChildLookup<int|string, \\'.$model->class.'> Never returned for this relationship.'."\n"
                    .'     * @throws \\LogicException Always; use an explicitly filtered child query instead.'."\n"
                    .'     */'."\n"
                    .'    public function '.$method.'(array $ids): \\rizwanjiwan\\commonorm\\ChildLookup'."\n    {\n"
                    ."        throw new \\LogicException('".$method."() requires a supported single integer/string owner key; use an explicitly filtered child query for this relationship.');\n    }\n";
            }
        }
        if ($ids > 1 && $generated !== null) {
            $code .= '    /** Defer ORM persistence only when the native composite component is already supplied.'."\n"
                .'     * A missing generated component requires save(), which inserts immediately on this manager\'s'."\n"
                .'     * connection. Complete identifiers use Doctrine\'s ordinary persistence rules without a flush.'."\n"
                .'     * Reload a model inserted through native save() before managed updates; do not persist the'."\n"
                .'     * original object as new. The caller owns flush/clear boundaries and its transaction.'."\n"
                .'     * @param \\'.$model->class.' $model New or managed matching model with a supplied native ID.'."\n"
                .'     * @return void'."\n"
                .'     * @throws \\TypeError If the model belongs to another repository.'."\n"
                .'     * @throws \\LogicException If the native composite component is missing; use save() instead.'."\n"
                .'     * @throws \\Exception If Doctrine rejects persistence, an incomplete identifier, or a closed manager.'."\n"
                .'     */'."\n"
                .'    public function persist(\\rizwanjiwan\\commonorm\\EntityInterface $model): void'."\n    {\n"
                .'        $this->assertModel($model);'."\n"
                .'        if ($model->get'.ucfirst($generated->name).'() === null) {'."\n"
                ."            throw new \\LogicException('persist() cannot defer a generated composite identifier; supply its generated component or use save() for immediate native insertion.');\n        }\n"
                .'        parent::persist($model);'."\n    }\n";
            $columns = [];
            $getters = [];
            $types = [];
            foreach ($model->fields as $field) {
                if ($field->name !== $generated->name) {
                    $columns[] = $field->column;
                    $getters[] = 'get'.ucfirst($field->name);
                    $types[] = $field->type;
                }
            }
            foreach ($model->associations as $association) {
                $columns[] = $association->column;
                $getters[] = 'get'.ucfirst($association->scalarName);
                $types[] = $this->targetField($association)->type;
            }
            $code .= '    /** Insert a native MySQL/SQLite generated component of a composite identifier.'."\n     * The insert uses this manager's existing connection and transaction and populates the ID.\n     * It does not commit, retry, dispatch ORM insert hooks, or attach the new model to ORM. Reload\n     * by its complete identifier before managed updates/removal. Discard it after a rollback, which\n     * cannot undo its assigned PHP ID. Existing/explicit IDs use ordinary ORM persistence and flush.\n     * @param \\".$model->class.' $model Matching model with all other required values supplied.'."\n     * @return void\n     * @throws \\TypeError If the model belongs to another repository.\n     * @throws \\Exception If persistence, type conversion, constraints, or native insertion fails.\n     */\n"
                .'    public function save(\\rizwanjiwan\\commonorm\\EntityInterface $model): void'."\n    {\n        \$this->assertModel(\$model);\n        if (\$model->get".ucfirst($generated->name)."() !== null) {\n            parent::save(\$model);\n            return;\n        }\n"
                .'        $connection = $this->entityManager->getConnection();'."\n"
                .'        $columns = [];'."\n";
            foreach ($columns as $column) { $code .= '        $columns[] = $connection->quoteIdentifier('.var_export($column, true).");\n"; }
            $placeholders = [];
            foreach ($columns as $position => $column) { $placeholders[] = ':p'.$position; }
            $code .= '        $statement = $connection->prepare(\'INSERT INTO \'.$connection->quoteIdentifier('.var_export($model->table, true).').\' (\'.implode(\', \', $columns).\') VALUES ('.implode(', ', $placeholders).")');\n";
            foreach ($getters as $position => $getter) {
                $code .= '        $statement->bindValue('.var_export('p'.$position, true).', $model->'.$getter.'(), '.var_export($types[$position], true).");\n";
            }
            $code .= '        $statement->executeStatement();'."\n        // Read the native identity on the same connection immediately after its successful insert.\n        \$model->set".ucfirst($generated->name)."((int) \$connection->lastInsertId());\n    }\n";
        }
        return $code."}\n";
    }

    /** Resolve a relationship's scalar target before writing any generated files.
     * @param Association $association Owning relationship.
     * @param list<string> $visited Relationships already followed while resolving a derived identifier.
     * @return Field Single target identifier definition.
     * @throws InvalidArgumentException If a target is missing, composite, or references a non-primary field.
     */
    private function targetField(Association $association, array $visited = []): Field
    {
        $key = $association->target.'.'.$association->referencedColumn;
        if (in_array($key, $visited, true)) { throw new InvalidArgumentException('Circular derived identifier '.$key.'.'); }
        $visited[] = $key;
        $model = $this->models[$association->target] ?? throw new InvalidArgumentException('Missing association target '.$association->target.'.');
        $field = null;
        $ids = 0;
        foreach ($model->fields as $candidate) {
            if ($candidate->identifier) { $ids++; }
            if ($candidate->column === $association->referencedColumn) { $field = $candidate; }
        }
        foreach ($model->associations as $candidate) {
            if ($candidate->identifier) { $ids++; }
            if ($candidate->column === $association->referencedColumn) {
                $target = $this->targetField($candidate, $visited);
                $field = new Field($candidate->scalarName, $candidate->column, $target->type, $candidate->nullable, $candidate->identifier);
            }
        }
        if ($field === null || !$field->identifier || $ids !== 1) { throw new InvalidArgumentException('Associations must reference a single primary-key column: '.$association->target); }
        return $field;
    }

    /** Convert database defaults into the public PHP representation used by new entities.
     * @param Field $field Mapped scalar field.
     * @return mixed Typed default, or null for uninitialized/absent defaults.
     * @throws InvalidArgumentException If an enum default does not name a valid ordinal.
     */
    private function defaultValue(Field $field): mixed
    {
        if (!array_key_exists('default', $field->options)) { return null; }
        $default = $field->options['default'];
        if ($field->labels() !== []) {
            return $field->labels()[(int) $default] ?? throw new InvalidArgumentException('Invalid enum default for '.$field->column.'.');
        }
        return match ($field->phpType()) {
            'int' => (int) $default, 'float' => (float) $default,
            'bool' => in_array($default, ['1', 'true', true, 1], true),
            'string', 'int|string' => (string) $default,
            default => null,
        };
    }

    /** Start a generated or application-owned PHP source file.
     * @param string $namespace Destination namespace.
     * @param bool $generated Whether the file is replaceable generated output.
     * @return string PHP header with an ownership marker when needed.
     */
    private function header(string $namespace, bool $generated = true): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n".($generated ? '/** '.Files::MARKER."; edit Doctrine XML and rebuild. */\n\n" : '').'namespace '.$namespace.";\n\n";
    }
}
