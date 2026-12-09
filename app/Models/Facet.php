<?php

namespace App\Models;

use App\Models\Concerns\HasVersions;
use App\Models\Concerns\Shareable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A typed piece of a blueprint, stored as a partial spec layer
 * (docs/plans/2026-10-31-blueprints-structures-settings.md):
 *
 * - structure: the project type's folders and core files (the old "base")
 * - tool: an optional tool that only adds files, folders, and packages
 * - package_set: a named list of packages for one language
 * - skill_set: a named group of skills, with the packages they need
 * - setting: a layer the cloud adds for a setting, such as sensitive data
 * - legacy, retired: old facets, kept so pinned blueprint versions resolve
 *
 * A blueprint stacks one structure and any tools and sets, in order. The
 * framework R package merges the stack, never the cloud.
 */
class Facet extends Model
{
    use HasFactory, HasVersions, Shareable;

    public const KINDS = ['structure', 'workflow', 'tool', 'package_set', 'skill_set', 'setting', 'legacy', 'retired'];

    /** Kinds a blueprint can add on top of its structure. */
    public const PIECES = ['tool', 'package_set', 'skill_set'];

    /** Groups for tools in the builder. Goes away with the Facets page. */
    public const CATEGORIES = [
        'outputs' => 'Outputs',
        'reproducibility' => 'Reproducibility',
        'packages' => 'Packages',
        'skills' => 'Skills',
    ];

    /** Kinds people can make and share. Framework writes tools and settings. */
    public const AUTHORED = ['structure', 'package_set', 'skill_set'];

    protected $guarded = [];

    protected $appends = ['handle'];

    // The link key opens an unlisted piece, so it leaves only through publicUrl()
    protected $hidden = ['public_key'];

    /**
     * Whether anyone may open its public page: structures, package sets, and
     * skill sets that are Framework's own, public, or unlisted.
     */
    public function isPublic(): bool
    {
        return in_array($this->kind, self::AUTHORED, true)
            && ($this->isSystem() || in_array($this->visibility, ['public', 'unlisted'], true));
    }

    /** Its public page. Null while private. */
    public function publicUrl(): ?string
    {
        if (! $this->isPublic()) {
            return null;
        }

        return route('pieces.public', $this->linkKey());
    }

    /** Where a short link to it goes. */
    public function shareUrl(): ?string
    {
        return $this->publicUrl();
    }

    protected function versionModel(): string
    {
        return FacetVersion::class;
    }

    protected function versionContent(): array
    {
        return ['layer', 'language_layers', 'manual_packages'];
    }

    protected function casts(): array
    {
        return ['language' => 'array', 'requires' => 'array', 'conflicts' => 'array'];
    }

    public function isStructure(): bool
    {
        return $this->kind === 'structure';
    }

    /** The kind the layers envelope labels this piece with. Clients know only base and facet. */
    /** A workflow's id as the spec names it (quarto, jupyter, or scripts), kept in category. */
    public function workflowId(): ?string
    {
        return $this->kind === 'workflow' ? $this->category : null;
    }

    public function layerKind(): string
    {
        return $this->isStructure() ? 'base' : 'facet';
    }
}
