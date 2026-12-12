<?php

namespace App\Mcp;

use App\Models\McpConnection;
use App\Support\ArtifactDisplay;
use App\Support\ArtifactPublisher;
use App\Support\ProjectData;
use App\Support\ProjectDefaults;

/**
 * The API operations offered as MCP tools, and the access level each needs.
 *
 * A tool runs as a request to /api/v1 (ApiDispatcher). Path parameters, the
 * query, and the JSON body become its arguments. Tools above a connection's
 * level are not listed at all; AccessPolicy checks each call as well.
 */
class ToolCatalog
{
    public const READ = 'read';

    public const FULL = 'full';

    /** @return array<string, array<string, mixed>> */
    public static function tools(): array
    {
        $project = ['slug' => ['type' => 'string', 'description' => 'The project slug, from projects_list.']];
        $report = ['report' => ['type' => 'string', 'description' => 'The report slug, from reports_list.']];
        $optionalProject = ['project' => ['type' => 'string', 'description' => 'A project slug, from projects_list. Optional.']];
        $language = ['language' => ['type' => 'string', 'enum' => ['r', 'python', 'stata'], 'description' => 'Keep only items for this language.']];

        return [
            'account_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/me',
                'title' => 'Show the account',
                'description' => 'The signed-in account: name and email.',
            ],
            'projects_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects',
                'title' => 'List projects',
                'description' => 'The account\'s projects, newest first, with slug, name, type, and language.',
            ],
            'projects_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects/{slug}', 'path_params' => $project,
                'title' => 'Show a project',
                'description' => 'One project: its blueprint, its GitHub repository and Pages site, its scaffold status (scaffold), whether its repository has the current setup (github.update_available, github.update), whether it is active, its public download link with share (a short link and QR code images for slides), and when it was created. While a scaffold is queued, github names the repository it will create.',
            ],
            'projects_create' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects',
                'hide' => ['token'],
                'body' => ['properties' => [
                    'name' => ['type' => 'string', 'maxLength' => 100],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'language' => ['type' => 'string', 'enum' => ['r', 'python', 'stata'], 'description' => 'Defaults to the blueprint\'s language, else the account\'s default language.'],
                    'blueprint' => ['type' => 'string', 'description' => 'A blueprint key from blueprints_list. Defaults to the account\'s default blueprint for the language.'],
                    'github' => ['type' => 'object', 'description' => 'Also create its GitHub repository. Needs the account\'s GitHub connection.', 'properties' => [
                        'owner' => ['type' => 'string', 'description' => 'The GitHub user or organization.'],
                        'name' => ['type' => 'string', 'description' => 'The repository name. Defaults to the project slug.'],
                        'private' => ['type' => 'boolean'],
                    ], 'required' => ['owner']],
                ], 'required' => ['name']],
                'title' => 'Create a project',
                'description' => 'Create a Framework project from a blueprint, or from the account\'s default blueprint for the language. The blueprint sets everything about the project; the account adds its author details. Its files are made on the user\'s computer (framework::new_project, fw new) or in a GitHub repository with github. Create one only when the user asks.',
            ],
            'projects_update' => [
                'level' => self::FULL, 'method' => 'PATCH', 'path' => '/projects/{slug}', 'path_params' => $project,
                'body' => ['properties' => [
                    'name' => ['type' => 'string', 'maxLength' => 100],
                    'description' => ['type' => 'string', 'maxLength' => 500],
                    'status' => ['type' => 'string', 'enum' => ['active', 'triaged', 'completed', 'inactive'], 'description' => 'Where the project stands. Only active projects show on the main Projects list; the others are a tab away.'],
                    'public_download' => ['type' => 'boolean', 'description' => 'true gives the project a link anyone can download it from as a zip, without an account (for students, say). Not for sensitive projects or private repositories.'],
                ], 'required' => []],
                'title' => 'Update a project',
                'description' => 'Rename a project, change its description, set its status (active, triaged, completed, or inactive), or turn its public download link on or off. Its slug and links stay the same. Turn on a public download only when the user asks.',
            ],
            'projects_setup_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects/setup',
                'query' => ['project' => ['type' => 'string', 'description' => 'The project slug, from projects_list.']],
                'title' => 'Show a project\'s packages and skills',
                'description' => 'The project\'s packages (name, source, version, auto_attach, repo) and skills, as its computers install them, with a revision. Pass the revision to projects_setup_packages_update.',
            ],
            'projects_setup_packages_update' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/setup/packages',
                'query' => ['project' => ['type' => 'string', 'description' => 'The project slug, from projects_list.']],
                'body' => ['properties' => [
                    'base_revision' => ['type' => 'string', 'description' => 'The revision from projects_setup_show.'],
                    'packages' => ['type' => 'array', 'description' => 'The full desired package list.', 'items' => ['type' => 'object', 'properties' => [
                        'name' => ['type' => 'string'],
                        'source' => ['type' => 'string', 'enum' => ['cran', 'bioc', 'github', 'pypi'], 'description' => 'Defaults to cran in R projects and pypi in Python projects.'],
                        'version' => ['type' => ['string', 'null']],
                        'auto_attach' => ['type' => 'boolean', 'description' => 'R only: whether scaffold() attaches it.'],
                        'repo' => ['type' => ['string', 'null'], 'description' => 'owner/name, for source github.'],
                    ], 'required' => ['name']]],
                    'remove' => ['type' => 'boolean', 'description' => 'Also remove packages missing from the list. Otherwise they are kept.'],
                    'force' => ['type' => 'boolean', 'description' => 'Apply even if the setup changed since base_revision.'],
                    'preview' => ['type' => 'boolean', 'description' => 'Report the changes without saving.'],
                ], 'required' => ['base_revision', 'packages']],
                // The tool's own dry_run shows the request; preview is the endpoint's dry_run
                'rename' => ['preview' => 'dry_run'],
                'title' => 'Update a project\'s packages',
                'description' => 'Set the project\'s package list: packages are added or changed, and missing ones removed only with remove. Changes this project\'s setup on Framework Cloud only, never its blueprint or package sets. Its GitHub repository keeps its files: projects_github_update opens a pull request with the new settings files. Computers get the change with pull_all() or fw pull. Run it with preview first and get the user\'s go-ahead.',
            ],
            'projects_data_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects/data',
                'query' => ['project' => ['type' => 'string', 'description' => 'The project slug, from projects_list.']],
                'title' => 'Show a project\'s data registry',
                'description' => 'The project\'s data catalog: each entry\'s dot-notation name (as data_read() takes it), path, type, delimiter, locked and private flags, description, and Stata names, with a revision. Definitions only: no data files or hashes. Pass the revision to projects_data_update.',
            ],
            'projects_data_update' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/data',
                'query' => ['project' => ['type' => 'string', 'description' => 'The project slug, from projects_list.']],
                'body' => ['properties' => [
                    'base_revision' => ['type' => 'string', 'description' => 'The revision from projects_data_show.'],
                    'entries' => ['type' => 'array', 'description' => 'The full desired entry list.', 'items' => ['type' => 'object', 'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Dot-notation name, such as inputs.raw.survey.'],
                        'path' => ['type' => 'string', 'description' => 'Relative to the project root, such as inputs/raw/survey.csv.'],
                        'type' => ['type' => ['string', 'null'], 'enum' => [...ProjectData::TYPES, null], 'description' => 'Left out, clients pick the type from the extension.'],
                        'delimiter' => ['type' => ['string', 'null'], 'enum' => [...ProjectData::DELIMITERS, null]],
                        'locked' => ['type' => 'boolean', 'description' => 'Whether reads must find the file unchanged.'],
                        'private' => ['type' => ['boolean', 'null']],
                        'description' => ['type' => ['string', 'null']],
                        'stata_names' => ['type' => ['object', 'null'], 'description' => 'Column name in the file -> Stata variable name, for fw_use.'],
                    ], 'required' => ['name', 'path']]],
                    'remove' => ['type' => 'boolean', 'description' => 'Also remove entries missing from the list. Otherwise they are kept.'],
                    'force' => ['type' => 'boolean', 'description' => 'Apply even if the registry changed since base_revision.'],
                    'preview' => ['type' => 'boolean', 'description' => 'Report the changes without saving.'],
                ], 'required' => ['base_revision', 'entries']],
                'rename' => ['preview' => 'dry_run'],
                'title' => 'Update a project\'s data registry',
                'description' => 'Set the project\'s data catalog: entries are added or changed, and missing ones removed only with remove. Definitions only: never upload data or hashes. Computers get the change with pull_all() or fw pull. Run it with preview first and get the user\'s go-ahead.',
            ],
            'projects_scaffold' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/scaffold', 'path_params' => $project,
                'body' => ['properties' => [
                    'github' => ['type' => 'object', 'description' => 'Only for a project with no repository yet: where to create it.', 'properties' => [
                        'owner' => ['type' => 'string', 'description' => 'The GitHub user or organization.'],
                        'name' => ['type' => 'string', 'description' => 'The repository name. Defaults to the project slug.'],
                        'private' => ['type' => 'boolean'],
                    ], 'required' => ['owner']],
                ], 'required' => []],
                'title' => 'Scaffold a project on GitHub',
                'description' => 'Retry a failed GitHub scaffold, or create and scaffold the repository for a project that has none (pass github). Scaffolding runs on GitHub Actions and takes a few minutes; follow it with projects_show (scaffold.scaffold_status: pending, running, done, or failed, with scaffold_error and scaffold_run_url).',
            ],
            'projects_github_update' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/github/update', 'path_params' => $project,
                'title' => 'Update a project\'s GitHub repository',
                'description' => 'Open a pull request on the project\'s repository with Framework\'s files built from its current setup: settings files and skills. An open Framework pull request is updated instead. Notebooks, scripts, and data stay as they are. It is built on the queue; projects_show reports it as github.update (status, pr_url, changed). Use it after projects_setup_packages_update when github.update_available is true.',
            ],
            'projects_github_link' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/github', 'path_params' => $project,
                'body' => ['properties' => [
                    'repository' => ['type' => 'string', 'description' => 'owner/name of a repository the Framework app can push to.'],
                ], 'required' => ['repository']],
                'title' => 'Link a project to a GitHub repository',
                'description' => 'Link a project to a repository that already exists, instead of scaffolding a new one. Nothing is written to the repository. Then projects_files_write can add files to it.',
            ],
            'projects_files_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects/{slug}/files', 'path_params' => $project,
                'title' => 'List a project\'s files',
                'description' => 'Every file in the project\'s GitHub repository (default branch), with sizes.',
            ],
            'projects_files_write' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/files', 'path_params' => $project,
                'body' => ['properties' => [
                    'files' => ['type' => 'array', 'description' => 'Files to create or replace.', 'items' => ['type' => 'object', 'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Path in the repository, such as notebooks/01-explore.qmd.'],
                        'content' => ['type' => 'string', 'description' => 'The file\'s text, or base64 with encoding base64.'],
                        'encoding' => ['type' => 'string', 'enum' => ['utf-8', 'base64'], 'description' => 'Defaults to utf-8.'],
                    ], 'required' => ['path', 'content']]],
                    'delete' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Paths to remove.'],
                    'message' => ['type' => 'string', 'description' => 'The commit message.'],
                ], 'required' => []],
                'title' => 'Write files to a project',
                'description' => 'Create, replace, or delete files in the project\'s GitHub repository, in one commit: notebooks, a README, small data. The project must have a repository whose scaffold is done, or a linked one. For large files, binary files, or a whole folder, use projects_files_upload.',
            ],
            'projects_files_upload' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/files/uploads', 'path_params' => $project,
                'body' => ['properties' => [
                    'path' => ['type' => 'string', 'description' => 'Where the file goes, such as inputs/raw/survey.csv. With unzip: the folder the zip\'s files go under (empty for the repository root).'],
                    'unzip' => ['type' => 'boolean', 'description' => 'The upload is a zip: commit every file in it.'],
                    'strip_top_folder' => ['type' => 'boolean', 'description' => 'With unzip: drop a single folder that holds everything, as in a GitHub Download ZIP.'],
                    'message' => ['type' => 'string', 'description' => 'The commit message.'],
                ], 'required' => []],
                'title' => 'Get a project file upload link',
                'description' => 'For a file on disk, a large or binary file, or a whole folder as a zip, up to 50 MB: returns a one-time link and a curl command that commits the file to the project\'s GitHub repository when run. If you can run commands, run it yourself; otherwise give it to the user. The link expires in 30 minutes.',
            ],
            'projects_delete' => [
                'level' => self::FULL, 'method' => 'DELETE', 'path' => '/projects/{slug}', 'path_params' => $project,
                'title' => 'Delete a project',
                'description' => 'Delete a project. Its artifacts, reports, collections, and tokens stop working until it is restored.'.' It goes to the Trash in Framework Cloud, where the user can restore it. Delete only when the user asks, and name what you will delete first.',
            ],
            'artifacts_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/artifacts', 'query' => $optionalProject,
                'title' => 'List published artifacts',
                'description' => 'Published figures, tables, models, data, and notebooks, with slug, kind, visibility, link, latest version, their project (null for none), and the projects they are linked to. Pass project for one project\'s own and linked artifacts; leave it out for the whole account.',
            ],
            'artifacts_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/artifacts/{artifact}',
                'path_params' => ['artifact' => ['type' => 'string', 'description' => 'The artifact slug, from artifacts_list.']],
                'query' => $optionalProject + ['version_number' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A version to read. Defaults to the latest.']],
                'title' => 'Show a published artifact',
                'description' => 'One artifact and its versions. For text content (a model\'s JSON, a CSV table, Markdown), content holds the version\'s content, up to 200 KB. Take estimates and counts from here, never invent them. Pass project when several projects have an artifact with this slug.',
            ],
            'artifacts_publish' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/artifacts',
                'rename' => ['artifact' => 'slug'],
                'body' => self::publishBody(),
                'title' => 'Publish an artifact',
                'description' => 'Publish a small saved file as an artifact, sent in the call: an HTML file as a notebook, a PNG or SVG as a figure, a CSV as a table, a PDF, Markdown, or a framework.artifact/v1 model JSON. Text goes in content, binary in content_base64. A figure can bring its phiz plot description (figure.phiz.json) in plot_description, which makes it a live chart. Use this only for files of a few hundred KB at most. For larger files, or a file on disk, use artifacts_upload instead. A project is optional. Publishing the same name again adds a version at the same link. New artifacts start private.',
            ],
            'artifacts_delete' => [
                'level' => self::FULL, 'method' => 'DELETE', 'path' => '/artifacts/{artifact}',
                'path_params' => ['artifact' => ['type' => 'string', 'description' => 'The artifact slug.']],
                'query' => $optionalProject,
                'title' => 'Delete an artifact',
                'description' => 'Delete an artifact with all its versions. Its links stop working, and reports and collections show it as unavailable. It goes to the Trash in Framework Cloud, with its files, where the user can restore it. Delete only when the user asks, and name what you will delete first. Pass project when several projects have an artifact with this slug.',
            ],
            'artifacts_flatten' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/artifacts/{artifact}/flatten',
                'path_params' => ['artifact' => ['type' => 'string', 'description' => 'The artifact slug.']],
                'query' => $optionalProject,
                'title' => 'Flatten an artifact\'s versions',
                'description' => 'Keep an artifact\'s newest version as version 1 and delete every older version for good, with its files; they do not go to the Trash. Links and embeds that name an old version go to the latest, and collections and reports pinned to an old version show version 1. The next publish continues after the highest old number. Works for every artifact kind. Flatten only when the user asks, and say first that older versions cannot be restored. Pass project when several projects have an artifact with this slug.',
            ],
            'artifacts_upload' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/artifacts/uploads',
                'rename' => ['artifact' => 'slug'],
                'body' => self::uploadBody(),
                'title' => 'Get an upload link',
                'description' => 'For a file on disk or too large to send in a call, up to 50 MB: returns a one-time upload link and a curl command that publishes the file when run. If you can run commands, run it yourself; otherwise give it to the user. A rendered Quarto site goes as a zip with its entrypoint. For a figure with a phiz plot description beside it (figure.phiz.json), pass plot_description_filename. A project is optional. The link expires in 30 minutes. New artifacts start private.',
            ],
            'artifacts_link' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{project}/linked-artifacts',
                'path_params' => ['project' => ['type' => 'string', 'description' => 'The project to list the artifact in.']],
                'body' => ['properties' => [
                    'artifact' => ['type' => 'string', 'description' => 'The artifact slug.'],
                    'from_project' => ['type' => 'string', 'description' => 'The artifact\'s own project. Leave out for an artifact with no project.'],
                ], 'required' => ['artifact']],
                'title' => 'Link an artifact to a project',
                'description' => 'List an artifact in another project, which may then use it in reports and collections. The artifact stays where it is; an artifact can be linked to several projects.',
            ],
            'artifacts_unlink' => [
                'level' => self::FULL, 'method' => 'DELETE', 'path' => '/projects/{project}/linked-artifacts/{artifact}',
                'path_params' => ['project' => ['type' => 'string'], 'artifact' => ['type' => 'string']],
                'query' => ['from_project' => ['type' => 'string', 'description' => 'The artifact\'s own project, when two linked artifacts share a slug.']],
                'title' => 'Unlink an artifact from a project',
                'description' => 'Stop listing a linked artifact in a project. The artifact itself is unchanged.',
            ],
            'reports_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/reports',
                'query' => ['project' => ['type' => 'string', 'description' => 'A project slug, from projects_list, to list only that project\'s reports.']],
                'title' => 'List reports',
                'description' => 'The account\'s reports, with slug, visibility, link, latest published version, and project: the slug to pass to the other report tools.',
            ],
            'reports_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/projects/{slug}/reports/{report}', 'path_params' => $project + $report,
                'title' => 'Show a report',
                'description' => 'One report: its draft blocks and its published versions.',
            ],
            'skills_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/skills', 'query' => $language,
                'title' => 'List skills',
                'description' => 'The Framework skills the account can use: agent instructions for working in Framework projects.',
            ],
            'skills_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/skills/{skill}',
                'path_params' => ['skill' => ['type' => 'string', 'description' => 'The skill key from skills_list, such as framework-reports, framework/framework-reports, or @owner/name.']],
                'query' => ['language' => ['type' => 'string', 'enum' => ['r', 'python', 'stata'], 'description' => 'The language version to read. Defaults to the skill\'s first.']],
                'title' => 'Show a skill',
                'description' => 'One skill\'s SKILL.md text, its version, whether this account can change it, public_url, the page anyone can open, and share, its link and QR code images for slides (both null while private). An unlisted skill opens only by public_url.',
            ],
            'skills_create' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/skills',
                'body' => self::skillBody(),
                'title' => 'Create a skill',
                'description' => 'Create a skill from SKILL.md text: frontmatter with name: and description:, then the instructions. It starts private. To change a built-in skill, create your own from its text under a new name.',
            ],
            'skills_update' => [
                'level' => self::FULL, 'method' => 'PUT', 'path' => '/skills/{skill}',
                'path_params' => ['skill' => ['type' => 'string', 'description' => 'The skill key from skills_list, such as framework-reports, framework/framework-reports, or @owner/name.']],
                'body' => self::skillBody(),
                'title' => 'Update a skill',
                'description' => 'Save a new version of one of the account\'s own skills from its full SKILL.md text. Read it with skills_show first and pass its version as expected_version. Keep its name: in the frontmatter. Earlier versions stay in its history.',
            ],
            'skills_delete' => [
                'level' => self::FULL, 'method' => 'DELETE', 'path' => '/skills/{skill}',
                'path_params' => ['skill' => ['type' => 'string', 'description' => 'One of the account\'s own skills, by key.']],
                'title' => 'Delete a skill',
                'description' => 'Delete one of the account\'s own skills. Projects that use it keep their copy.'.' It goes to the Trash in Framework Cloud, where the user can restore it. Delete only when the user asks, and name what you will delete first.',
            ],
            'blueprints_options' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/blueprints/options',
                'title' => 'List blueprint parts',
                'description' => 'What a blueprint is built from: structures (folder layouts), notebook tools, environment tools (renv for R and uv for Python), package sets, skill sets, and skills. Each blueprint uses one language and notebook format. Use the keys in blueprints_preview and blueprints_create.',
            ],
            'blueprints_show' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/blueprints/{blueprint}',
                'path_params' => ['blueprint' => ['type' => 'string', 'description' => 'The blueprint key from blueprints_list, such as framework/project or @owner/name.']],
                'title' => 'Show a blueprint',
                'description' => 'One blueprint\'s choices (structure, tools, package sets, skill sets, skills, settings, extra YAML, languages, and workflows), its version, and whether this account can change it. Start a new blueprint from these choices to adapt a built-in one.',
            ],
            'blueprints_preview' => [
                'level' => self::READ, 'method' => 'POST', 'path' => '/blueprints/preview', 'read_only' => true,
                'body' => self::blueprintBody(preview: true),
                'title' => 'Preview a blueprint',
                'description' => 'The files and folders a project from these blueprint choices would get, for one language and workflow, without saving anything. Use it to propose a blueprint and show the user before creating it. A problem with the choices comes back as problem.',
            ],
            'blueprints_create' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/blueprints',
                'body' => self::blueprintBody(),
                'title' => 'Create a blueprint',
                'description' => 'Save a blueprint from choices: a structure, tools, package sets, skill sets, skills, settings, and extra settings.yml YAML. Preview it with blueprints_preview and get the user\'s go-ahead first. It starts private. Projects can then start from it with projects_create.',
            ],
            'blueprints_update' => [
                'level' => self::FULL, 'method' => 'PUT', 'path' => '/blueprints/{blueprint}',
                'path_params' => ['blueprint' => ['type' => 'string', 'description' => 'The blueprint key from blueprints_list, such as framework/project or @owner/name.']],
                'body' => self::blueprintBody(),
                'title' => 'Update a blueprint',
                'description' => 'Save a new version of one of the account\'s own blueprints from the full choices (read them with blueprints_show, change what is needed, send them all). Projects already made from it keep the version they used.',
            ],
            'blueprints_list' => [
                'level' => self::READ, 'method' => 'GET', 'path' => '/blueprints', 'query' => $language,
                'title' => 'List blueprints',
                'description' => 'The project blueprints the account can start from.',
            ],
            'reports_create' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/reports',
                'body' => self::reportBody(creating: true),
                'title' => 'Create a report',
                'description' => 'Create a report: an ordered page of Markdown text and published artifacts. Give a project slug to put it in that project, or leave project out: a report with no project can use any artifact in the account. It starts private and unpublished unless publish is true. The response\'s project is the slug for the other report tools.',
            ],
            'reports_update' => [
                'level' => self::FULL, 'method' => 'PATCH', 'path' => '/projects/{slug}/reports/{report}', 'path_params' => $project + $report,
                'body' => self::reportBody(creating: false),
                'title' => 'Update a report draft',
                'description' => 'Change a report\'s draft. blocks replaces the whole draft, so send every block you want to keep. Published versions do not change until you publish.',
            ],
            'reports_delete' => [
                'level' => self::FULL, 'method' => 'DELETE', 'path' => '/projects/{slug}/reports/{report}', 'path_params' => $project + $report,
                'title' => 'Delete a report',
                'description' => 'Delete a report. Its links, and every published version, stop opening.'.' It goes to the Trash in Framework Cloud, where the user can restore it. Delete only when the user asks, and name what you will delete first.',
            ],
            'reports_publish' => [
                'level' => self::FULL, 'method' => 'POST', 'path' => '/projects/{slug}/reports/{report}/publish', 'path_params' => $project + $report,
                'title' => 'Publish a report',
                'description' => 'Publish the report\'s draft as a new version at its stable link. Artifacts are pinned at their latest versions unless a block names one. Publish only when the user asks.',
            ],
        ];
    }

    /** May a connection at this access level use a tool at this level? */
    public static function allows(string $access, string $level): bool
    {
        return match ($level) {
            self::READ => true,
            self::FULL => $access === McpConnection::ACCESS_FULL,
            default => false,
        };
    }

    /** @return array{properties: array<string, mixed>, required: list<string>} */
    private static function blueprintBody(bool $preview = false): array
    {
        $choices = [
            'language' => ['type' => 'string', 'enum' => ['r', 'python', 'stata'], 'description' => 'The blueprint\'s single language.'],
            'workflow' => ['type' => 'string', 'enum' => ['quarto', 'jupyter', 'scripts'], 'description' => 'One notebook workflow. Stata uses scripts automatically.'],
            'notebook_format' => ['type' => 'string', 'enum' => ['quarto', 'rmarkdown', 'jupyter'], 'description' => 'Notebook file format. R Markdown requires R and the Quarto workflow. Omit for Stata.'],
            'agents' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => [...ProjectDefaults::AGENTS, 'other', 'none']], 'description' => 'Preferred agent files for projects from this blueprint. None disables agent files and skills. Other writes AGENTS.md for any compatible agent.'],
            'structure' => ['type' => 'string', 'description' => 'A structure key from blueprints_options, such as framework/project.'],
            'tools' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean'], 'description' => 'Tool keys from blueprints_options, each true to include, such as {"quarto": true, "renv": true}.'],
            'package_sets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Package set keys.'],
            'package_overrides' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean'], 'description' => 'Individual package choices by name. True adds a catalog package; false removes it even when selected sets include it.'],
            'package_auto_attach' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean'], 'description' => 'R only: load selected packages with library() when scaffold() runs. Overrides each package set\'s auto_attach flag. Python and Stata have no auto-import equivalent.'],
            'package_definitions' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'properties' => [
                'source' => ['type' => 'string', 'enum' => ['cran', 'bioc', 'github', 'pypi']],
                'repo' => ['type' => 'string', 'description' => 'GitHub only: owner/name.'],
                'version' => ['type' => 'string'],
                'auto_attach' => ['type' => 'boolean', 'description' => 'R only.'],
            ], 'required' => ['source', 'auto_attach']], 'description' => 'Packages from no package set, by name, each with its source, such as {"fixest": {"source": "cran", "auto_attach": false}}. R takes cran, bioc, and github; Python takes pypi and github.'],
            'skill_sets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Skill set keys.'],
            'skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Skill keys, beyond those the skill sets add.'],
            'excluded_skills' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Skill keys to remove, including members of selected sets.'],
            'settings' => ['type' => 'object', 'properties' => [
                'sensitive' => ['type' => 'boolean', 'description' => 'Private and public data folders, and rules that keep private data from AI assistants.'],
                'git' => ['type' => 'boolean'],
                'hooks' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ProjectDefaults::HOOKS]],
                'ai' => ['type' => 'boolean', 'description' => 'Agent files and skills for AI assistants.'],
            ]],
            'templates' => ['type' => 'object', 'properties' => [
                'notebook' => ['type' => 'string', 'description' => 'Quarto or R Markdown notebook template, for stubs/notebook-default.qmd or .Rmd.'],
                'script' => ['type' => 'string', 'description' => 'Script template, for stubs/script-default.R or .py.'],
                'slides' => ['type' => 'string', 'description' => 'RevealJS slides template, for stubs/notebook-revealjs.qmd.'],
            ], 'description' => 'Files make_notebook(), make_script(), and make_revealjs() start from. Empty uses Framework\'s own. Templates keep {{ title }}, {{ date }}, {{ author }}, and similar placeholders. R and Python only.'],
            'extra_yaml' => ['type' => 'string', 'description' => 'More settings.yml settings, as YAML.'],
        ];
        if ($preview) {
            return [
                'properties' => $choices + ['workflow' => ['type' => 'string', 'enum' => ['quarto', 'jupyter', 'scripts'], 'description' => 'Notebooks with Quarto or Jupyter, or scripts only. Stata uses scripts.']],
                'required' => ['language', 'structure', 'workflow'],
            ];
        }

        return [
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 100],
                'description' => ['type' => 'string', 'maxLength' => 1000],
                'visibility' => ['type' => 'string', 'enum' => ['private', 'unlisted', 'public'], 'description' => 'Defaults to private. Public and unlisted blueprints get a page anyone can open, with a QR code; unlisted ones stay out of listings. Make one public or unlisted only when the user asks.'],
            ] + $choices + [
                'notes' => ['type' => 'string', 'description' => 'A short note for the version history.'],
            ],
            'required' => ['name', 'language', 'structure'],
        ];
    }

    /** @return array{properties: array<string, mixed>, required: list<string>} */
    private static function skillBody(): array
    {
        return [
            'properties' => [
                'content' => ['type' => 'string', 'description' => 'The whole SKILL.md: frontmatter (name:, description:) and the instructions. Up to 64 KB.'],
                'language' => ['type' => 'string', 'enum' => ['r', 'python', 'stata'], 'description' => 'For a skill with a version per language: which one this text is.'],
                'visibility' => ['type' => 'string', 'enum' => ['private', 'unlisted', 'public'], 'description' => 'Defaults to private. Public and unlisted skills get a page anyone can open, with a QR code; unlisted ones stay out of listings and open only by that link. Make one public or unlisted only when the user asks.'],
                'notes' => ['type' => 'string', 'description' => 'A short note for the version history.'],
                'expected_version' => ['type' => 'integer', 'minimum' => 1, 'description' => 'For updates: the version you read. A newer one stops the save.'],
            ],
            'required' => ['content'],
        ];
    }

    /** @return array{properties: array<string, mixed>, required: list<string>} */
    private static function uploadBody(): array
    {
        $body = self::publishBody();
        unset($body['properties']['content'], $body['properties']['content_base64'], $body['properties']['plot_description']);
        $body['properties']['plot_description_filename'] = ['type' => 'string', 'description' => 'For an SVG or PNG figure: its phiz plot description file on disk, such as figure.phiz.json. The command then sends both files.'];
        $body['properties']['filename']['description'] = 'The file name with its extension, as it is on disk, such as analysis.html or site.zip. The extension sets the kind.';

        return $body;
    }

    /** @return array{properties: array<string, mixed>, required: list<string>} */
    private static function publishBody(): array
    {
        return [
            'properties' => [
                'project' => ['type' => 'string', 'description' => 'The project to publish to, by slug. Leave out to publish with no project.'],
                'filename' => ['type' => 'string', 'description' => 'The file name with its extension, such as analysis.html, flipper-and-mass.png, or site.zip. The extension sets the kind.'],
                'content' => ['type' => 'string', 'description' => 'The file as text, for HTML, Markdown, CSV, JSON, or SVG.'],
                'content_base64' => ['type' => 'string', 'description' => 'The file, base64-encoded, for PNG, PDF, and other binary files. Keep it small; use artifacts_upload for larger files.'],
                'entrypoint' => ['type' => 'string', 'description' => 'For a zip: the HTML page to open, such as index.html.'],
                'artifact' => ['type' => 'string', 'description' => 'The artifact name in the link, such as penguin-body-mass. Defaults to the file name. Reuse a name to add a version.'],
                'title' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'visibility' => ['type' => 'string', 'enum' => ['private', 'unlisted', 'public'], 'description' => 'Who can open it. New artifacts start private. Ask the user before choosing public.'],
                'password' => ['type' => 'string', 'minLength' => 8],
                'kind' => ['type' => 'string', 'enum' => ArtifactPublisher::KINDS, 'description' => 'Overrides the kind read from the file name. A code_snippet is a framework.artifact/v1 JSON file of code and printed output. A dag is a .dagitty file of DAGitty model text, or framework.artifact/v1 JSON that carries it. A tree is a project\'s folder structure as framework.artifact/v1 JSON; the R, Python, and Stata packages and fw build it.'],
                'display' => ['type' => 'object', 'additionalProperties' => ['type' => 'boolean'], 'description' => 'What embeds of the artifact show, as setting names to true or false. Every setting is on unless set false; settings not named keep their value. Settings: '.implode(', ', ArtifactDisplay::keys()).'. For example {"analysis": false} hides a DAG\'s adjustment sets.'],
                'plot_description' => ['type' => 'string', 'description' => 'For an SVG or PNG figure: its phiz plot description as JSON text, such as the figure.phiz.json Framework writes beside a published ggplot. Cloud draws the figure as a live chart and keeps the image as the fallback.'],
            ],
            'required' => ['filename'],
        ];
    }

    /** @return array{properties: array<string, mixed>, required: list<string>} */
    private static function reportBody(bool $creating): array
    {
        $block = [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'enum' => ['text', 'artifact']],
                'id' => ['type' => 'string', 'description' => 'A stable id for the block. Optional; give one to update the block later.'],
                'text' => ['type' => 'string', 'description' => 'For text blocks: Markdown. Raw HTML in Markdown is removed.'],
                'format' => ['type' => 'string', 'enum' => ['html'], 'description' => 'For text written as HTML. Only basic tags are kept.'],
                'document_id' => ['type' => 'integer', 'description' => 'Artifact ID from artifacts_list. Use it when several artifacts have the same slug.'],
                'artifact' => ['type' => 'string', 'description' => 'For artifact blocks: the published artifact\'s slug in the report\'s project, or anywhere in the account for a report with no project.'],
                'version_number' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Pin an artifact version. Defaults to the latest when published.'],
                'caption' => ['type' => 'string'],
                'share_unlisted' => ['type' => 'boolean', 'description' => 'Show an unlisted artifact in an unlisted report.'],
            ],
            'required' => ['type'],
        ];

        return [
            'properties' => ($creating ? ['project' => ['type' => 'string', 'description' => 'A project slug, from projects_list. Leave it out for a report with no project.']] : []) + [
                'title' => ['type' => 'string', 'maxLength' => 200],
                'description' => ['type' => 'string'],
                'slug' => ['type' => 'string', 'description' => 'The link\'s slug. Generated from the title if left out.'],
                'visibility' => ['type' => 'string', 'enum' => ['private', 'unlisted', 'public'], 'description' => 'Who can read the published report. Ask the user before choosing public.'],
                'password' => ['type' => 'string', 'minLength' => 8],
                'remove_password' => ['type' => 'boolean'],
                'blocks' => ['type' => 'array', 'maxItems' => 100, 'items' => $block, 'description' => 'The page, in order.'],
                'markdown' => ['type' => 'string', 'description' => 'Instead of blocks: the whole page as one Markdown text block.'],
                'publish' => ['type' => 'boolean', 'description' => 'Publish right after saving.'],
            ],
            'required' => $creating ? ['title'] : [],
        ];
    }
}
