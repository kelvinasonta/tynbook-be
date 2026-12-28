<?php

namespace Modules\Operations\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Operations\Data\OperationsPayloadData;
use Modules\Operations\Models\PayrollRun;
use Modules\Operations\Models\Project;

class QueryOperationsAction
{
    /**
     * @return Collection<int, PayrollRun>
     */
    public function listPayrollRuns(): Collection
    {
        return PayrollRun::with('items')->latest('id')->limit(100)->get();
    }

    public function findProject(int $projectId): Project
    {
        return Project::findOrFail($projectId);
    }

    public function updateProject(int $projectId, OperationsPayloadData $data): Project
    {
        $project = Project::findOrFail($projectId);
        $project->update($data->attributes);

        return $project->fresh();
    }
}
