<?php

namespace App\Observers;

use App\Models\LearningEvent;
use App\Models\MongoDocument;
use App\Models\Progress;
use App\Services\DashboardCache;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class DashboardObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(MongoDocument $model): void
    {
        if ($model instanceof Progress || $model instanceof LearningEvent) {
            DashboardCache::invalidate('progress:'.$model->user_id);
        } else {
            DashboardCache::invalidate('catalog');
        }
    }

    public function deleted(MongoDocument $model): void
    {
        $this->saved($model);
    }
}
