<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Resources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class ResourceController extends Controller
{
    public function index(Request $request, string $resource)
    {
        $c = $this->config($request, $resource);
        $q = $c['model']::query()->with($c['with'] ?? [])->withCount($c['count'] ?? []);
        $this->scope($q, $c, $request);

        if ($term = trim((string) $request->query('search'))) {
            $q->where(function ($w) use ($c, $term) {
                foreach ($c['search'] as $column) {
                    $w->orWhere($column, 'like', "%$term%");
                }
            });
        }
        $filterable = array_merge(array_keys($c['rules']), array_keys($c['defaults'] ?? []));
        foreach (array_intersect(['status', 'month', 'employee_id', 'stage', 'job_opening_id', 'type', 'year'], $filterable) as $filter) {
            if ($request->filled($filter)) {
                $q->where($filter, $request->query($filter));
            }
        }

        return $q->orderByDesc($c['order'] ?? 'id')->paginate($this->perPage($request));
    }

    public function store(Request $request, string $resource)
    {
        $c = $this->config($request, $resource);
        $user = $request->user();

        if (! in_array($user->role, $c['write'], true)) {
            abort_unless(($c['self'] ?? false) && $user->employeeId(), 403);
            $request->merge(['employee_id' => $user->employeeId()]);
        }
        $data = $request->validate($this->rules($c, null));
        $this->guardTeam($c, $request, $data['employee_id'] ?? null);

        $data += $c['defaults'] ?? [];
        if (isset($c['stamp'])) {
            $data[$c['stamp']] = $user->id;
        }
        abort_if($c['noStore'] ?? false, 405);
        $row = $c['model']::create($data);
        if (isset($c['afterStore'])) {
            $c['afterStore']($row);
        }
        Audit::log("$resource.create", "#{$row->id}");

        return response()->json($row->load($c['with'] ?? []), 201);
    }

    public function update(Request $request, string $resource, int $id)
    {
        $c = $this->config($request, $resource);
        abort_unless(in_array($request->user()->role, $c['write'], true), 403);
        abort_if($c['noEdit'] ?? false, 405);
        $row = $this->find($c, $request, $id);
        $this->guardLocked($c, $row);

        $data = $request->validate($this->rules($c, $row->id));
        $this->guardTeam($c, $request, $row->employee_id);
        $this->guardTeam($c, $request, $data['employee_id'] ?? null);
        $row->update($data);
        Audit::log("$resource.update", "#{$row->id}");

        return $row->load($c['with'] ?? []);
    }

    public function destroy(Request $request, string $resource, int $id)
    {
        $c = $this->config($request, $resource);
        $user = $request->user();
        $row = $this->find($c, $request, $id);

        if (! in_array($user->role, $c['write'], true)) {
            abort_unless(($c['self'] ?? false) && $row->employee_id === $user->employeeId(), 403);
        }
        $this->guardLocked($c, $row);
        $this->guardTeam($c, $request, $row->employee_id);

        try {
            $row->delete();
        } catch (QueryException) {
            abort(422, 'This record is in use and cannot be deleted.');
        }
        if (isset($c['afterDelete'])) {
            $c['afterDelete']($row);
        }
        Audit::log("$resource.delete", "#$id");

        return response()->noContent();
    }

    private function config(Request $request, string $resource): array
    {
        $c = Resources::get($resource);
        abort_unless(in_array($request->user()->role, $c['read'], true), 403);

        return $c;
    }

    private function scope($query, array $c, Request $request): void
    {
        $user = $request->user();
        if (! isset($c['own']) || $user->isHr()) {
            return;
        }
        // Money records (selfOnly) are private even from line managers.
        $ids = ($c['selfOnly'] ?? false) ? array_filter([$user->employeeId()]) : $user->visibleEmployeeIds();
        $query->whereIn($c['own'], $ids);
    }

    private function find(array $c, Request $request, int $id): Model
    {
        $q = $c['model']::query();
        $this->scope($q, $c, $request);

        return $q->findOrFail($id);
    }

    private function guardLocked(array $c, Model $row): void
    {
        abort_if(isset($c['lockedUnless']) && $row->status !== $c['lockedUnless'], 422, 'This record has been processed and can no longer be changed.');
    }

    /** Managers may only write records about their direct reports. */
    private function guardTeam(array $c, Request $request, $employeeId): void
    {
        if (($c['team'] ?? false) && $employeeId) {
            abort_unless($request->user()->canDecideFor((int) $employeeId), 403, 'You can only do this for your own team.');
        }
    }

    private function rules(array $c, ?int $id): array
    {
        return array_map(fn ($rule) => is_string($rule) ? str_replace('{id}', (string) ($id ?? 'NULL'), $rule) : $rule, $c['rules']);
    }
}
