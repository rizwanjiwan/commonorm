<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\DBAL\Schema\AbstractAsset;

/** Excludes migration bookkeeping only while generating a diff, retaining the project's ownership filter. */
class SchemaFilter
{
    /** @var callable(string|AbstractAsset): bool|null Original DBAL schema-ownership filter. */
    private readonly mixed $original;
    private readonly ?string $expression;

    /** Retain existing ownership and optional native command filtering.
     * @param callable(string|AbstractAsset): bool|null $original Original DBAL filter.
     * @param string|null $expression Native migrations:diff filter-expression option.
     * @return void
     */
    public function __construct(?callable $original, ?string $expression)
    {
        $this->original = $original;
        $this->expression = $expression;
    }

    /** Apply every filter without treating an unrelated table as project-owned.
     * @param string|AbstractAsset $asset DBAL schema asset.
     * @return bool Whether diff generation may include the asset.
     * @throws \InvalidArgumentException If a filter expression is invalid.
     */
    public function __invoke(string|AbstractAsset $asset): bool
    {
        $name = $asset instanceof AbstractAsset ? $asset->getName() : $asset;
        $matches = $this->expression === null ? 1 : preg_match($this->expression, $name);
        if ($matches === false) { throw new \InvalidArgumentException('Invalid schema filter expression.'); }
        return $name !== ConfigurationLoader::VERSION_TABLE && ($this->original === null || ($this->original)($asset)) && $matches === 1;
    }
}
