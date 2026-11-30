<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\UploadedFiles;
use Illuminate\Http\Request;

/** The PDFs and images already uploaded to a project, for a form to pick one from. */
class UploadedFileController extends Controller
{
    public function index(Request $request, Project $project, UploadedFiles $files)
    {
        $this->authorize('view', $project);

        return response()->json(['files' => $files->list($request->user(), $project->id)]);
    }
}
