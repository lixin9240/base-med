<?php

namespace App\Services\Gyz;

use App\Models\ExamAnswer;
use App\Models\ExamRecord;
use App\Models\SystemConfig;
use App\Models\Video;
use App\Models\VideoProgress;
use App\Models\VisitRecord;
use App\Services\Traits\FiltersByMedicalStaff;
use Illuminate\Support\Collection;

/**
 * 数据统计服务：大盘、各视频答题情况、最容易答错的题（支持医护筛选）
 */
class StatisticsService
{
    use FiltersByMedicalStaff;

    /**
     * 环节展示名
     */
    public const STAGE_LABELS = ['pretest' => '前测', 'posttest' => '后测', 'both' => '前测/后测'];

    /**
     * 2.6.1 统计大盘（指标卡）
     *
     * @return array<string, mixed>
     */
    public function overview(?int $isMedicalStaff = null): array
    {
        $query = ExamRecord::query();
        $this->applyMedicalStaffFilter($query, $isMedicalStaff);

        $agg = $query
            ->selectRaw('COUNT(*) AS total_times, ROUND(AVG(pretest_score)) AS pre_avg_accuracy, ROUND(AVG(posttest_score)) AS post_avg_accuracy, SUM(result_status = ?) AS pass_times', ['pass'])
            ->first();

        $totalTimes = (int) ($agg->total_times ?? 0);
        $entryTotal = $this->answeredEntryTotal($isMedicalStaff);
        // 总点击量：可归属到视频的 visit_record 记录数，保证与各视频点击量合计一致
        $clickTotal = array_sum($this->clicksByVideo($isMedicalStaff));

        return [
            'video_total' => Video::count(),
            'video_online' => Video::query()->where('status', 1)->count(),
            'click_total' => $clickTotal,
            // 总观看时长（秒）：video_progress.watched_seconds 合计，同样按医护身份筛选
            'watch_total_seconds' => $this->watchTotalSeconds($isMedicalStaff),
            'answer_total_times' => $totalTimes,
            'answer_entry_total' => $entryTotal,
            'avg_accuracy' => $totalTimes > 0 ? (int) $agg->post_avg_accuracy : null,
            'pre_avg_accuracy' => $totalTimes > 0 ? (int) $agg->pre_avg_accuracy : null,
            'post_avg_accuracy' => $totalTimes > 0 ? (int) $agg->post_avg_accuracy : null,
            'pass_rate' => $totalTimes > 0 ? (int) round($agg->pass_times / $totalTimes * 100) : null,
            'pass_score' => $this->configValue('pass_score', 60),
            'is_medical_staff' => $isMedicalStaff,
        ];
    }

    /**
     * 公共端：进入答题页人数（visit_record 记录数，按医护身份筛选）
     */
    public function answeredEntryTotal(?int $isMedicalStaff = null): int
    {
        $query = VisitRecord::query();
        $this->applyVisitMedicalStaffFilter($query, $isMedicalStaff);

        return $query->count();
    }

    /**
     * 公共端：总观看时长（video_progress.watched_seconds 合计，按医护身份筛选）
     */
    public function watchTotalSeconds(?int $isMedicalStaff = null): int
    {
        $query = VideoProgress::query();
        $this->applyVisitMedicalStaffFilter($query, $isMedicalStaff, 'video_progress.user_id');

        // watched_seconds 为 DECIMAL(9,2)，四舍五入为整秒
        return (int) round((float) $query->sum('watched_seconds'));
    }

    /**
     * 按视频聚合点击量（visit_record 按 COALESCE(video_id, share_link.video_id) 归属，
     * 仅保留 video 表中存在的视频，与各视频点击量返回的集合一致）。
     *
     * @return array<int, int> video_id => click_times
     */
    private function clicksByVideo(?int $isMedicalStaff = null): array
    {
        $query = VisitRecord::query()
            ->leftJoin('video_share_link', 'visit_record.share_link_id', '=', 'video_share_link.id');

        $this->applyVisitMedicalStaffFilter($query, $isMedicalStaff);

        return $query
            ->selectRaw('COALESCE(visit_record.video_id, video_share_link.video_id) AS click_video_id, COUNT(*) AS click_times')
            ->whereExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('video')
                    ->whereRaw('video.id = COALESCE(visit_record.video_id, video_share_link.video_id)');
            })
            ->groupByRaw('COALESCE(visit_record.video_id, video_share_link.video_id)')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->click_video_id => (int) $row->click_times])
            ->all();
    }

    /**
     * 按「是否医护人员」筛选访问记录（点击量、进入答题页人数）。
     *
     * 身份来自学前答题第一题「请问您是否为医护人员？」：
     * 尚未完成看完答题时答案暂存在 exam_pretest，完成后落到 exam_record。
     * 约定：1=医护；0=非医护（含未采集 null、从未作答的访问）；未传不筛。
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $userIdColumn 与 visit_record.id 对应的用户列（visit_record / video_progress 等表使用）
     */
    private function applyVisitMedicalStaffFilter($query, ?int $isMedicalStaff, string $userIdColumn = 'visit_record.id'): void
    {
        if ($isMedicalStaff === null || $isMedicalStaff === '') {
            return;
        }

        if ((int) $isMedicalStaff === 1) {
            $query->where(function ($inner) use ($userIdColumn) {
                $inner->whereExists(function ($sub) use ($userIdColumn) {
                    $sub->selectRaw('1')
                        ->from('exam_record')
                        ->whereColumn('exam_record.user_id', $userIdColumn)
                        ->where('exam_record.is_medical_staff', 1);
                })->orWhereExists(function ($sub) use ($userIdColumn) {
                    $sub->selectRaw('1')
                        ->from('exam_pretest')
                        ->whereColumn('exam_pretest.user_id', $userIdColumn)
                        ->where('exam_pretest.is_medical_staff', 1);
                });
            });

            return;
        }

        $query->whereNotExists(function ($sub) use ($userIdColumn) {
            $sub->selectRaw('1')
                ->from('exam_record')
                ->whereColumn('exam_record.user_id', $userIdColumn)
                ->where('exam_record.is_medical_staff', 1);
        })->whereNotExists(function ($sub) use ($userIdColumn) {
            $sub->selectRaw('1')
                ->from('exam_pretest')
                ->whereColumn('exam_pretest.user_id', $userIdColumn)
                ->where('exam_pretest.is_medical_staff', 1);
        });
    }

    /**
     * 公共端：H5 顶部「人已答题」展示人数（仅供展示，非真实统计）
     *
     * 传入 video_id 时按视频 ID 哈希生成该视频专属的固定起点（1000~4999），
     * 再按访客 dr_id 在起点附近 ±40 小幅浮动：不同视频起点不同，同一访客同一视频保持一致。
     * 未传 video_id 时回退为全站访问量 + 2000 保底展示。
     */
    public function videoEntryPeopleTotal(?int $videoId, ?string $drId = null): int
    {
        if ($videoId === null || $videoId <= 0) {
            return VisitRecord::query()->count() + 2000;
        }

        // 每个视频固定的展示起点，保证不同视频数字各不相同
        $total = 1000 + (crc32('video:' . $videoId) % 4000);

        // 同一视频下按访客编号做小幅浮动，避免所有人都看到完全一样的数字
        if ($drId !== null && $drId !== '') {
            $total += (crc32($drId . ':video:' . $videoId) % 81) - 40;
        }

        return max(0, $total);
    }

    /**
     * 2.6.2 各视频答题情况
     *
     * @return array<int, array<string, mixed>>
     */
    public function videoList(?int $isMedicalStaff = null): array
    {
        $videos = Video::query()
            ->with('category:id,name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $statsQuery = ExamRecord::query();
        $this->applyMedicalStaffFilter($statsQuery, $isMedicalStaff);

        $stats = $statsQuery
            ->selectRaw('video_id, COUNT(*) AS answer_times, ROUND(AVG(pretest_score)) AS pre_avg_accuracy, ROUND(AVG(posttest_score)) AS post_avg_accuracy, SUM(result_status = ?) AS pass_times', ['pass'])
            ->groupBy('video_id')
            ->get()
            ->keyBy('video_id');

        return $videos->map(function (Video $video) use ($stats) {
            $stat = $stats->get($video->id);

            return [
                'video_id' => (int) $video->id,
                'title' => $video->title,
                'category_name' => $video->category->name ?? null,
                'status' => (int) $video->status,
                'answer_times' => $stat ? (int) $stat->answer_times : 0,
                'avg_accuracy' => $stat ? (int) $stat->post_avg_accuracy : null,
                'pre_avg_accuracy' => $stat ? (int) $stat->pre_avg_accuracy : null,
                'post_avg_accuracy' => $stat ? (int) $stat->post_avg_accuracy : null,
                'pass_rate' => $stat ? (int) round($stat->pass_times / $stat->answer_times * 100) : null,
            ];
        })->values()->all();
    }

    /**
     * 2.6.5 各视频点击量（visit_record 按视频聚合，按医护身份筛选）
     *
     * @return array<int, array<string, mixed>>
     */
    public function videoClickList(?int $isMedicalStaff = null): array
    {
        $videos = Video::query()
            ->with('category:id,name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $clicks = $this->clicksByVideo($isMedicalStaff);

        return $videos->map(function (Video $video) use ($clicks) {
            return [
                'video_id' => (int) $video->id,
                'title' => $video->title,
                'category_name' => $video->category->name ?? null,
                'status' => (int) $video->status,
                'click_times' => $clicks[(int) $video->id] ?? 0,
            ];
        })->values()->all();
    }

    /**
     * 2.6.6 各视频总观看时长（video_progress 按视频聚合，按医护身份筛选）
     *
     * @return array<int, array<string, mixed>>
     */
    public function videoWatchList(?int $isMedicalStaff = null): array
    {
        $videos = Video::query()
            ->with('category:id,name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $query = VideoProgress::query();
        $this->applyVisitMedicalStaffFilter($query, $isMedicalStaff, 'video_progress.user_id');

        $watches = $query
            ->selectRaw('video_id, SUM(watched_seconds) AS watch_seconds')
            ->groupBy('video_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->video_id => (int) round((float) $row->watch_seconds)])
            ->all();

        return $videos->map(function (Video $video) use ($watches) {
            return [
                'video_id' => (int) $video->id,
                'title' => $video->title,
                'category_name' => $video->category->name ?? null,
                'status' => (int) $video->status,
                'watch_seconds' => $watches[(int) $video->id] ?? 0,
            ];
        })->values()->all();
    }

    /**
     * 2.6.3 最容易答错的题
     *
     * @return array<int, array<string, mixed>>
     */
    public function wrongQuestion(?int $isMedicalStaff = null): array
    {
        $query = ExamAnswer::query()
            ->join('exam_record', 'exam_answer.exam_record_id', '=', 'exam_record.id')
            ->join('question', 'exam_answer.question_id', '=', 'question.id')
            ->join('video', 'exam_record.video_id', '=', 'video.id');

        $this->applyMedicalStaffFilter($query, $isMedicalStaff, 'exam_record.is_medical_staff');

        $rows = $query
            ->selectRaw('exam_record.video_id, video.title AS video_title, exam_answer.question_id, question.stem, exam_answer.stage, COUNT(*) AS answer_times, SUM(exam_answer.is_correct = 0) AS wrong_times')
            ->groupBy('exam_record.video_id', 'video.title', 'exam_answer.question_id', 'question.stem', 'exam_answer.stage')
            ->get();

        $result = collect();

        foreach ($rows->groupBy(fn ($row) => (int) $row->video_id) as $videoRows) {
            $topPre = $this->topWrongQuestion($videoRows->where('stage', 'pretest'));
            $topPost = $this->topWrongQuestion($videoRows->where('stage', 'posttest'));

            if ($topPre !== null && $topPost !== null && (int) $topPre->question_id === (int) $topPost->question_id) {
                $result->push($this->mergeWrongQuestion($topPre, $topPost));
                continue;
            }

            if ($topPre !== null) {
                $result->push($this->toWrongQuestionRow($topPre));
            }

            if ($topPost !== null) {
                $result->push($this->toWrongQuestionRow($topPost));
            }
        }

        return $result
            ->sortByDesc(fn ($row) => [$row['wrong_rate'], $row['answer_times']])
            ->values()
            ->all();
    }

    /**
     * 每个视频最容易答错的题（导出「各视频答题情况」用）
     *
     * @return Collection<int, array{stem: string, wrong_rate: int}>
     */
    public function mostWrongQuestionByVideo(?int $isMedicalStaff = null): Collection
    {
        $query = ExamAnswer::query()
            ->join('exam_record', 'exam_answer.exam_record_id', '=', 'exam_record.id')
            ->join('question', 'exam_answer.question_id', '=', 'question.id');

        $this->applyMedicalStaffFilter($query, $isMedicalStaff, 'exam_record.is_medical_staff');

        $rows = $query
            ->selectRaw('exam_record.video_id, question.stem, COUNT(*) AS answer_times, SUM(exam_answer.is_correct = 0) AS wrong_times')
            ->groupBy('exam_record.video_id', 'question.stem')
            ->get();

        return $rows
            ->groupBy(fn ($row) => (int) $row->video_id)
            ->map(function (Collection $group) {
                $top = $group
                    ->sortByDesc(fn ($row) => (float) $row->wrong_times / (float) $row->answer_times)
                    ->first();

                return [
                    'stem' => (string) $top->stem,
                    'wrong_rate' => (int) round((float) $top->wrong_times / (float) $top->answer_times * 100),
                ];
            });
    }

    private function topWrongQuestion(Collection $rows): ?object
    {
        return $rows
            ->sortByDesc(fn ($row) => (float) $row->wrong_times / (float) $row->answer_times)
            ->first();
    }

    private function toWrongQuestionRow(object $row, ?string $stage = null): array
    {
        return [
            'question_id' => (int) $row->question_id,
            'stem' => $row->stem,
            'video_title' => $row->video_title,
            'stage' => $stage ?? $row->stage,
            'answer_times' => (int) $row->answer_times,
            'wrong_rate' => (int) round((float) $row->wrong_times / (float) $row->answer_times * 100),
        ];
    }

    private function mergeWrongQuestion(object $pre, object $post): array
    {
        $answerTimes = (int) $pre->answer_times + (int) $post->answer_times;
        $wrongTimes = (int) $pre->wrong_times + (int) $post->wrong_times;

        return [
            'question_id' => (int) $pre->question_id,
            'stem' => $pre->stem,
            'video_title' => $pre->video_title,
            'stage' => 'both',
            'answer_times' => $answerTimes,
            'wrong_rate' => $answerTimes > 0 ? (int) round($wrongTimes / $answerTimes * 100) : 0,
        ];
    }

    public function configValue(string $key, int $default): int
    {
        $value = SystemConfig::query()->where('config_key', $key)->value('config_value');

        return $value === null ? $default : (int) $value;
    }
}
