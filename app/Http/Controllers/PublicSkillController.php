<?php

namespace App\Http\Controllers;

use App\Models\Skill;
use App\Support\Docs\Markdown;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * GET /s/{key}: a skill's public page, for anyone with the link. Only
 * Framework's own, public, and unlisted skills have one; skills people make
 * start private. It shows the instructions a project in each language gets.
 */
class PublicSkillController extends Controller
{
    public function __invoke(Request $request, string $key): View
    {
        $skill = Skill::where('public_key', $key)->with('owner', 'latestVersion')->firstOrFail();
        abort_unless($skill->isPublic() && $skill->latestVersion, 404);

        $languages = $skill->language ? array_values(array_intersect($skill->language, ['r', 'python', 'stata'])) : [];
        $language = in_array($request->query('language'), $languages, true) ? $request->query('language') : ($languages[0] ?? 'r');
        $source = $skill->latestVersion->contentFor($language);
        // Agents read the frontmatter; people read what follows it
        $body = preg_replace('/\A---\R.*?\R---\R?/s', '', $source);

        return view('skills.public', [
            'skill' => $skill,
            'language' => $language,
            'languages' => $languages,
            'html' => Markdown::render($body)['html'],
            // An unlisted skill opens in the app by its link key, never its id alone
            'appUrl' => $skill->appUrl(),
        ]);
    }
}
