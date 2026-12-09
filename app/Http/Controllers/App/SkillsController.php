<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Skill;
use App\Models\SkillTag;
use App\Models\User;
use App\Support\Docs\Markdown;
use App\Support\Library;
use App\Support\ProjectDefaults;
use App\Support\Share;
use App\Support\SkillTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SkillsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Skills/Index', [
            'skills' => Skill::listedFor($user)->with(['owner', 'latestVersion', 'tags'])
                ->orderByRaw('user_id is not null')->orderBy('position')->orderBy('key')
                ->get()->map(fn ($s) => Library::skill($s, $user)),
            'language' => self::preferredLanguage($user),
            'tagOptions' => SkillTag::options(),
            'categories' => SkillTags::categories(),
        ]);
    }

    /** Catalogs start at the saved environment preference. */
    public static function preferredLanguage(User $user): string
    {
        $language = ProjectDefaults::chosenLanguage($user) ?? 'r';

        return in_array($language, ['r', 'python', 'stata'], true) ? $language : 'r';
    }

    /**
     * GET /skills/{skill}?language=r: the whole skill, rendered, exactly as
     * a project in that language gets it, with its source beside.
     */
    public function show(Request $request, Skill $skill): Response
    {
        $user = $request->user();
        abort_unless($skill->isOpenTo($user, $request->query('key')), 404);
        $skill->load('owner', 'latestVersion');

        $languages = $skill->language ?: ['r', 'python', 'stata'];
        $asked = $request->query('language');
        $language = in_array($asked, $languages, true) ? $asked : (in_array(self::preferredLanguage($user), $languages, true) ? self::preferredLanguage($user) : $languages[0]);
        $source = $skill->latestVersion->contentFor($language);
        // Agents read the frontmatter; people read what follows it
        $body = preg_replace('/\A---\R.*?\R---\R?/s', '', $source);

        return Inertia::render('Skills/Show', [
            'skill' => Library::skill($skill, $user),
            'language' => $language,
            // Languages with their own text, where the reader can switch
            'variants' => $skill->language ? array_values(array_intersect($skill->language, ['r', 'python', 'stata'])) : [],
            'html' => Markdown::render($body)['html'],
            'source' => $source,
            'from' => in_array($request->query('from'), ['skills', 'skill-sets'], true) ? $request->query('from') : 'skills',
            'share' => Share::for($skill),
            // An unlisted skill opened by its link keeps the key for Copy and edit
            'link_key' => $skill->isListedFor($user) ? null : $request->query('key'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Skills/Edit', ['skill' => null, 'content' => self::STARTER, 'tagOptions' => SkillTag::options(), 'language' => self::preferredLanguage($request->user())]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $this->validated($request, null);

        $existing = Skill::withTrashed()->where('user_id', $user->id)->where('key', $data['key'])->first();
        if ($existing) {
            throw ValidationException::withMessages(['content' => $existing->trashed()
                ? "A deleted skill is named {$data['key']}. Restore it from the Trash, or choose another name."
                : "You already have a skill named {$data['key']}."]);
        }

        $skill = Skill::create([
            'user_id' => $user->id,
            'key' => $data['key'],
            'name' => $data['title'],
            'description' => $data['description'],
            'summary' => $data['summary'],
            'language' => $data['language'],
            'visibility' => $data['visibility'],
        ]);
        $skill->tags()->sync($data['tags'] ?? []);
        $skill->publishVersion(['content' => $data['content'], 'files' => [], 'notes' => $data['notes']]);

        return to_route('skills.edit', $skill)->with('status', 'skill-saved');
    }

    /** Owners get the editor; anyone else who can open a skill reads it. */
    public function edit(Request $request, Skill $skill): Response|RedirectResponse
    {
        $key = $request->query('key');
        abort_unless($skill->isOpenTo($request->user(), $key), 404);
        if (! $skill->isEditableBy($request->user())) {
            return to_route('skills.show', ['skill' => $skill] + ($skill->isListedFor($request->user()) ? [] : ['key' => $key]));
        }

        return Inertia::render('Skills/Edit', [
            'skill' => Library::skill($skill->load('owner'), $request->user()) + [
                'versions' => $skill->versions()->get(['id', 'version', 'notes', 'created_at']),
            ],
            'content' => $skill->latestVersion->contentFor($request->query('language', $skill->language[0] ?? 'r')),
            'variant' => $request->query('language', $skill->language[0] ?? 'r'),
            'tagOptions' => SkillTag::options(),
        ]);
    }

    public function update(Request $request, Skill $skill): RedirectResponse
    {
        abort_unless($skill->isEditableBy($request->user()), 403);

        $data = $this->validated($request, $skill);

        DB::transaction(function () use ($skill, $data) {
            $skill = Skill::whereKey($skill->id)->lockForUpdate()->firstOrFail();
            if (isset($data['expected_version']) && $skill->latestVersion->version !== $data['expected_version']) {
                throw ValidationException::withMessages(['content' => 'The skill changed. Reload before saving.']);
            }
            // A skill with text per language keeps its languages and variants
            $variants = $skill->latestVersion->variants;
            $skill->update(['name' => $data['title'], 'description' => $data['description'], 'summary' => $data['summary'], 'visibility' => $data['visibility']]
                + ($variants ? [] : ['language' => $data['language']]));
            if ($data['tags'] !== null) {
                $skill->tags()->sync($data['tags']);
            }
            $content = $data['content'];
            if ($data['variant'] !== 'r') {
                $variants = $variants ?? [];
                $variants[$data['variant']] = $content;
                $content = $skill->latestVersion->content;
            }
            $skill->publishVersion(['content' => $content, 'variants' => $variants, 'files' => $skill->latestVersion->files ?? [], 'bundle_files' => $skill->latestVersion->bundle_files, 'base_version_id' => $skill->latestVersion->id, 'notes' => $data['notes']]);
        });

        return back()->with('status', 'skill-saved');
    }

    public function fork(Request $request, Skill $skill): RedirectResponse
    {
        $user = $request->user();
        abort_unless($skill->isOpenTo($user, $request->input('key')), 404);

        // A skill in the Trash keeps its name
        $existing = Skill::withTrashed()->where('user_id', $user->id)->where('key', $skill->key)->first();
        if ($existing) {
            return back()->withErrors(['skill' => $existing->trashed()
                ? "A deleted skill is named {$skill->key}. Restore it from the Trash, or choose another name."
                : "You already have a skill named {$skill->key}."]);
        }

        $source = $skill->latestVersion;
        $copy = Skill::create([
            'user_id' => $user->id,
            'key' => $skill->key,
            'name' => $skill->name,
            'description' => $skill->description,
            'summary' => $skill->summary,
            'language' => $skill->language,
            'visibility' => 'private',
            'forked_from_id' => $source->id,
        ]);
        $copy->publishVersion([
            'content' => $source->content,
            'variants' => $source->variants,
            'files' => $source->files ?? [],
            'bundle_files' => $source->bundle_files,
            'notes' => "Forked from {$skill->handle} v{$source->version}",
        ]);

        return to_route('skills.edit', ['skill' => $copy, 'copy' => 1])->with('status', 'skill-forked');
    }

    public function restore(Request $request, Skill $skill): RedirectResponse
    {
        abort_unless($skill->isEditableBy($request->user()), 403);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'expected_version' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($skill, $data) {
            $skill = Skill::whereKey($skill->id)->lockForUpdate()->firstOrFail();
            $head = $skill->latestVersion;
            if ($head->version !== $data['expected_version']) {
                throw ValidationException::withMessages(['content' => 'The skill changed. Reload before restoring.']);
            }
            $source = $skill->versions()->where('version', $data['version'])->firstOrFail();
            $skill->publishVersion($source->only(['content', 'variants', 'files', 'bundle_files']) + [
                'base_version_id' => $head->id, 'notes' => 'Restored version '.$source->version,
            ]);
        });

        return back()->with('status', 'skill-saved');
    }

    public function destroy(Request $request, Skill $skill): RedirectResponse
    {
        abort_unless($skill->isEditableBy($request->user()) && ! $skill->isSystem(), 403);

        $skill->delete();

        return to_route('skills.index');
    }

    /**
     * The skill's name and description come from its SKILL.md frontmatter,
     * which is what assistants read. A saved skill keeps its name.
     *
     * @return array{key: string, description: string, content: string, visibility: string, notes: ?string}
     */
    private function validated(Request $request, ?Skill $skill): array
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'max:65536'],
            'visibility' => ['required', Rule::in(Skill::VISIBILITIES)],
            'language' => ['nullable', Rule::in(['r', 'python', 'stata'])],
            'tags' => ['sometimes', 'array', 'max:30'],
            'tags.*' => ['integer', 'distinct', Rule::exists('skill_tags', 'id')],
            'notes' => ['nullable', 'string', 'max:500'],
            'expected_version' => ['sometimes', 'integer', 'min:1'],
            'variant' => ['sometimes', Rule::in(['r', 'python', 'stata'])],
        ]);

        ['key' => $key, 'description' => $description, 'title' => $title, 'summary' => $summary] = Skill::frontmatter($data['content'], 'content');

        if ($skill && $key !== Skill::frontmatter($skill->latestVersion->contentFor($data['variant'] ?? ($skill->language[0] ?? 'r')), 'content')['key']) {
            throw ValidationException::withMessages(['content' => "This skill is named {$skill->key}. Fork it to make one with a new name."]);
        }

        return [
            'tags' => $data['tags'] ?? null,
            'key' => $key,
            'title' => $title,
            'description' => $description,
            'summary' => $summary,
            'content' => $data['content'],
            'visibility' => $data['visibility'],
            'language' => filled($data['language'] ?? null) ? [$data['language']] : null,
            'notes' => $data['notes'] ?? null,
            'expected_version' => $data['expected_version'] ?? null,
            'variant' => $data['variant'] ?? ($skill?->language[0] ?? 'r'),
        ];
    }

    private const STARTER = <<<'MD'
        ---
        name: my-skill
        description: Use when ... (say when an assistant should load this skill)
        metadata:
          title: My skill
          summary: One short line for people browsing skills
        ---

        # My skill

        Explain the task, the rules, and the reasons behind them.

        MD;
}
