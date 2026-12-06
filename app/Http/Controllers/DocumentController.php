<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller
{
    public function index(Request $request)
    {
        return $this->ownOnly(Document::with('employee:id,name,code'), $request)->orderByDesc('id')->paginate($this->perPage($request));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'title' => 'required|string|max:150',
            'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png,doc,docx',
        ]);
        $doc = Document::create([
            'employee_id' => $data['employee_id'], 'title' => $data['title'],
            'path' => $request->file('file')->store('documents', 'local'),
            'original_name' => $request->file('file')->getClientOriginalName(),
        ]);
        Audit::log('document.upload', "#{$doc->id}");

        return response()->json($doc, 201);
    }

    public function download(Request $request, int $id)
    {
        $doc = $this->ownOnly(Document::query(), $request)->findOrFail($id);

        return Storage::disk('local')->download($doc->path, $doc->original_name);
    }

    public function destroy(Document $document)
    {
        Storage::disk('local')->delete($document->path);
        Audit::log('document.delete', "#{$document->id}");
        $document->delete();

        return response()->noContent();
    }

    private function ownOnly($query, Request $request)
    {
        return $request->user()->isHr() ? $query : $query->where('employee_id', $request->user()->employeeId());
    }
}
