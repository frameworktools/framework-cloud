<?php

namespace App\Http\Controllers;

use App\Http\Controllers\App\FacetsController;
use App\Models\Facet;
use App\Support\LayerSummary;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * GET /p/{key}: a structure's, package set's, or skill set's public page,
 * for anyone with the link. Only Framework's own, public, and unlisted ones
 * have one; pieces people make start private. It lists what the piece adds
 * to a project, and signed-in readers can copy it.
 */
class PublicPieceController extends Controller
{
    public const KIND_NAMES = ['structure' => 'Structure', 'package_set' => 'Package set', 'skill_set' => 'Skill set'];

    public function __invoke(Request $request, string $key): View
    {
        $piece = Facet::where('public_key', $key)->with('owner', 'latestVersion')->firstOrFail();
        abort_unless($piece->isPublic() && $piece->latestVersion, 404);

        return view('pieces.public', [
            'piece' => $piece,
            'kindName' => self::KIND_NAMES[$piece->kind],
            'summary' => LayerSummary::of($piece->latestVersion->catalogLayer()),
            'forkUrl' => url('/'.FacetsController::PATHS[$piece->kind]."/{$piece->id}/fork"),
            // An unlisted piece copies by its link key, never its id alone
            'linkKey' => $piece->visibility === 'unlisted' && ! $piece->isSystem() ? $piece->public_key : null,
        ]);
    }
}
