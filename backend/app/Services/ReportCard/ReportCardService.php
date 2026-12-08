<?php

declare(strict_types=1);

namespace App\Services\ReportCard;

use App\Models\Student;
use App\Models\Term;
use App\Models\AcademicDecision;
use App\Models\StudentEnrollment;
use App\Models\Assessment;
use App\Models\AcademicYear;
use App\Services\Attendance\AttendanceService;
use App\Services\Grades\GradesService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Builds bilingual, printable term report cards.
 */
class ReportCardService
{
    public function __construct(
        private readonly GradesService $grades,
        private readonly AttendanceService $attendance,
    ) {
    }

    /** @return array<string, mixed> */
    public function buildData(Student $student, Term $term): array
    {
        $student->load(['parents']);
        $enrollment = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('academic_year_id', $term->academic_year_id)
            ->with(['schoolClass.academicYear.school', 'schoolClass.formMaster'])
            ->first();
        $reportClass = $enrollment?->schoolClass;
        if ($reportClass === null && $student->academic_year_id === $term->academic_year_id) {
            $student->load('schoolClass');
            $reportClass = $student->schoolClass;
        }
        abort_if($reportClass === null, 422, 'The student was not enrolled in the academic year for this term.');
        $report = $this->grades->termReportForStudent($student, $term);
        $published = Assessment::query()->published()->where('class_id', $reportClass->id)->where('term_id', $term->id)
            ->with(['entries' => fn ($q) => $q->where('student_id', $student->id)])->get();
        $sequenceColumns = [];
        foreach ($published->groupBy(fn (Assessment $assessment): string => trim((string) $assessment->title) ?: 'Sequence') as $label => $items) {
            $sequenceColumns[$label] = ['id' => $label, 'label' => $label];
        }
        $sequenceColumns = array_values($sequenceColumns);
        $grades = collect($report['subjects'])->map(function (array $grade) use ($published): array {
            $grade['assessments'] = collect($published)->where('subject_id', $grade['subject_id'])->map(function (Assessment $assessment): array {
                $entry = $assessment->entries->first();
                $mark = $entry?->score !== null ? round((float) $entry->score / (float) $assessment->max_score * 20, 2) : null;
                return ['assessment_id' => $assessment->id, 'column_label' => trim((string) $assessment->title) ?: 'Sequence', 'average' => $mark];
            })->values()->all();
            return $grade;
        })->all();

        $rank = null;
        $classAverage = null;
        if ($reportClass) {
            $ranking = $this->grades->classRanking($reportClass, $term);
            $averages = array_values(array_filter(
                array_column($ranking, 'average'),
                static fn ($average): bool => $average !== null,
            ));
            if ($averages !== []) {
                $classAverage = round(array_sum($averages) / count($averages), 2);
            }
            foreach ($ranking as $row) {
                if ($row['student']['id'] === $student->id) {
                    $rank = ['position' => $row['rank'], 'total' => count($ranking)];
                    break;
                }
            }
        }

        $attendance = $this->attendance->studentSummary($student->id, $term->id);
        $primary = $student->parents->firstWhere('pivot.is_primary', true) ?? $student->parents->first();
        $language = $reportClass?->language === 'en' ? 'en' : 'fr';
        $school = $reportClass?->academicYear?->school;
        $decision = AcademicDecision::query()
            ->where('student_id', $student->id)
            ->where('academic_year_id', $term->academic_year_id)
            ->first();

        return [
            'school' => [
                'name' => $school?->school_name ?? config('app.name', 'Clyvero ERP'),
                'motto' => $school?->slogan ?? env('SCHOOL_MOTTO', 'Excellence · Integrity · Service'),
                'logo_url' => $school?->logo && Storage::disk('public')->exists($school->logo)
                    ? Storage::disk('public')->path($school->logo)
                    : null,
                'secondary_logo_url' => $school?->secondary_logo && Storage::disk('public')->exists($school->secondary_logo)
                    ? Storage::disk('public')->path($school->secondary_logo)
                    : null,
                'header_image_url' => $school?->document_header_image && Storage::disk('public')->exists($school->document_header_image)
                    ? Storage::disk('public')->path($school->document_header_image)
                    : null,
                'header_image_settings' => $school?->documentHeaderImageSettings(),
                'primary_color' => $school?->primary_color ?: '#1D4ED8',
                'secondary_color' => $school?->secondary_color ?: '#0F766E',
                'header' => $school?->document_header,
                'footer' => $school?->document_footer,
                'principal_name' => $school?->principal_name,
                'principal_title' => $school?->principal_title,
                'stamp_url' => $school?->student_id_card_stamp && Storage::disk('public')->exists($school->student_id_card_stamp)
                    ? Storage::disk('public')->path($school->student_id_card_stamp)
                    : null,
            ],
            'language' => $language,
            'labels' => $this->labels($language),
            'student' => [
                'full_name' => $student->full_name,
                'admission_number' => $student->admission_number,
                'gender' => ucfirst($student->gender->value),
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'photo_url' => $student->photo_url,
                'class' => $reportClass?->name,
                'form_master' => $reportClass?->formMaster?->full_name,
                'academic_year' => $reportClass?->academicYear?->title,
                'parent' => $primary?->full_name,
            ],
            'term' => [
                'name' => $term->name,
                'start_date' => $term->start_date->toDateString(),
                'end_date' => $term->end_date->toDateString(),
            ],
            'grades' => $grades,
            'sequence_columns' => $sequenceColumns,
            'overall' => [
                'average' => $report['overall_average'],
                'class_average' => $classAverage,
                'total_coefficient' => $report['total_coefficient'],
                'remark' => $this->remarkFor(
                    $report['overall_average'],
                    $language,
                    $school?->report_card_remarks,
                ),
                'rank' => $rank,
            ],
            'attendance' => $attendance,
            'academic_decision' => $decision ? [
                'status' => $decision->final_decision->value,
                'label' => $decision->final_decision->label($language),
                'teacher_appreciation' => $decision->teacher_appreciation,
                'class_council_recommendation' => $decision->class_council_recommendation,
            ] : null,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    public function downloadPdf(Student $student, Term $term): Response
    {
        $data = $this->buildData($student, $term);
        $pdf = Pdf::loadView('reports.report-card-compact', $data)->setPaper('a4');
        $filename = sprintf(
            'report-card_%s_%s.pdf',
            preg_replace('/\W+/', '-', strtolower($student->full_name)),
            preg_replace('/\W+/', '-', strtolower($term->name)),
        );

        return $pdf->download($filename);
    }

    public function streamPdf(Student $student, Term $term): Response
    {
        $data = $this->buildData($student, $term);
        $pdf = Pdf::loadView('reports.report-card-compact', $data)->setPaper('a4');

        return $pdf->stream("report-{$student->admission_number}.pdf");
    }

    public function downloadExcel(Student $student, Term $term): StreamedResponse
    {
        $data = $this->buildData($student, $term);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Report Card');
        $columns = $data['sequence_columns'] ?? [];
        $headers = array_merge(['Subject'], array_map(static fn (array $column): string => $column['label'], $columns), ['Note /20', 'Coefficient', 'Total', 'Appreciation']);
        $sheet->fromArray([['REPORT CARD'], ['Student', $data['student']['full_name']], ['Class', $data['student']['class']], ['Term', $data['term']['name']], [], $headers]);
        $row = 7;
        foreach ($data['grades'] as $grade) {
            $values = array_map(static function (array $column) use ($grade): ?float {
                $assessment = collect($grade['assessments'] ?? [])->firstWhere('column_label', $column['label']);
                return $assessment['average'] ?? null;
            }, $columns);
            $weighted = $grade['average'] === null ? null : round($grade['average'] * (float) $grade['coefficient'], 2);
            $sheet->fromArray([array_merge([$grade['name']], $values, [$grade['average'], $grade['coefficient'], $weighted, $grade['average'] === null ? '-' : ($grade['average'] >= 10 ? 'Pass' : 'Needs improvement')])], null, "A{$row}");
            $row++;
        }
        foreach (range(1, count($headers)) as $column) $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        $sheet->getStyleByColumnAndRow(1, 6, count($headers), 6)->getFont()->setBold(true);
        $filename = 'report-card-'.preg_replace('/\W+/', '-', strtolower($student->full_name)).'.xlsx';
        return response()->streamDownload(function () use ($book): void { (new Xlsx($book))->save('php://output'); }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @return array<string, mixed> */
    public function buildAnnualData(Student $student, AcademicYear $year): array
    {
        $enrollment = StudentEnrollment::query()->where('student_id', $student->id)->where('academic_year_id', $year->id)
            ->with(['schoolClass.subjects', 'schoolClass.academicYear.school'])->first();
        $class = $enrollment?->schoolClass;
        abort_if($class === null, 422, 'The student was not enrolled in this academic year.');
        $terms = Term::query()->where('academic_year_id', $year->id)->orderBy('sequence')->get();
        $visibleTermIds = $terms->whereIn('status', [Term::STATUS_ACTIVE, Term::STATUS_CLOSED])->pluck('id');
        $assessments = Assessment::query()->published()->where('class_id', $class->id)->whereIn('term_id', $visibleTermIds)
            ->with(['entries' => fn ($q) => $q->where('student_id', $student->id)])->get();
        $assessmentLabels = [];
        foreach ($assessments->groupBy('term_id') as $termId => $termAssessments) {
            foreach ($termAssessments->values() as $index => $assessment) {
                $assessmentLabels[$assessment->id] = trim((string) $assessment->title) ?: 'ES'.($index + 1);
            }
        }
        $rows = [];
        foreach ($class->subjects as $subject) {
            $subjectAssessments = $assessments->where('subject_id', $subject->id)->map(function (Assessment $assessment) use ($assessmentLabels): array {
                $entry = $assessment->entries->first();
                $average = $entry?->score !== null ? round(((float) $entry->score / (float) $assessment->max_score) * 20, 2) : null;
                return ['term_id' => $assessment->term_id, 'title' => $assessment->title, 'column_label' => $assessmentLabels[$assessment->id] ?? trim((string) $assessment->title), 'average' => $average,
                    'coefficient' => (float) $assessment->weight, 'weighted' => $average === null ? null : round($average * (float) $assessment->weight, 2)];
            })->values()->all();
            $rows[] = ['id' => $subject->id, 'name' => $subject->name, 'code' => $subject->code,
                'group' => (int) ($subject->pivot->report_group ?? 1), 'coefficient' => (float) $subject->pivot->coefficient,
                'assessments' => $subjectAssessments];
        }
        $groupTotals = [];
        foreach ([1, 2, 3] as $group) {
            $groupRows = collect($rows)->where('group', $group);
            $weighted = $groupRows->flatMap(fn (array $row) => $row['assessments'])->whereNotNull('weighted')->sum('weighted');
            $weights = $groupRows->flatMap(fn (array $row) => $row['assessments'])->whereNotNull('average')->sum('coefficient');
            $groupTotals[$group] = ['weighted_total' => round($weighted, 2), 'average' => $weights > 0 ? round($weighted / $weights, 2) : null];
        }
        $evaluationColumns = [];
        foreach ($terms as $term) {
            foreach ($assessments->where('term_id', $term->id)->values() as $index => $assessment) {
                $label = $assessmentLabels[$assessment->id] ?? (trim((string) $assessment->title) ?: 'ES'.($index + 1));
                $key = $term->id.'-'.$label;
                $evaluationColumns[$key] ??= ['key' => $key, 'term_id' => $term->id, 'term_name' => $term->name, 'label' => $label];
            }
        }
        return ['student' => ['id' => $student->id, 'full_name' => $student->full_name, 'admission_number' => $student->admission_number,
            'class' => $class->name, 'academic_year' => $year->title], 'terms' => $terms->map(fn (Term $term) => ['id' => $term->id, 'name' => $term->name, 'sequence' => $term->sequence])->values(),
            'subjects' => $rows, 'evaluation_columns' => array_values($evaluationColumns), 'group_totals' => $groupTotals];
    }

    public function downloadAnnualExcel(Student $student, AcademicYear $year): StreamedResponse
    {
        $data = $this->buildAnnualData($student, $year);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Annual Report');
        $sheet->fromArray([['ANNUAL REPORT CARD'], ['Student', $data['student']['full_name']], ['Class', $data['student']['class']], ['Academic year', $data['student']['academic_year']], []]);
        $sequenceHeaders = [];
        foreach ($data['terms'] as $term) {
            $termColumns = collect($data['evaluation_columns'] ?? [])->where('term_id', $term['id'])->values();
            $sequenceHeaders = array_merge($sequenceHeaders, $termColumns->isEmpty() ? ['-'] : $termColumns->pluck('label')->all());
        }
        $headers = array_merge(['Subject'], $sequenceHeaders, ['Note /20', 'Coefficient', 'Total', 'Appreciation']);
        $sheet->fromArray([['']], null, 'A5');
        $columnOffset = 2;
        foreach ($data['terms'] as $term) {
            $termColumns = collect($data['evaluation_columns'] ?? [])->where('term_id', $term['id'])->count();
            $span = max(1, $termColumns);
            $start = $columnOffset;
            $end = $columnOffset + $span - 1;
            $startLetter = Coordinate::stringFromColumnIndex($start);
            $endLetter = Coordinate::stringFromColumnIndex($end);
            $sheet->setCellValue("{$startLetter}5", strtoupper($term['name']));
            if ($end > $start) $sheet->mergeCells("{$startLetter}5:{$endLetter}5");
            $columnOffset = $end + 1;
        }
        $sheet->fromArray([$headers], null, 'A6');
        $row = 7;
        foreach ($data['subjects'] as $subject) {
            $marks = collect($subject['assessments'])->pluck('average')->filter(fn ($value) => $value !== null);
            $weighted = collect($subject['assessments'])->pluck('weighted')->filter(fn ($value) => $value !== null)->sum();
            $sequenceMarks = [];
            foreach ($data['terms'] as $term) {
                $termColumns = collect($data['evaluation_columns'] ?? [])->where('term_id', $term['id'])->values();
                if ($termColumns->isEmpty()) { $sequenceMarks[] = null; continue; }
                foreach ($termColumns as $column) {
                    $assessment = collect($subject['assessments'])->first(fn (array $item): bool => $item['term_id'] === $column['term_id'] && ($item['column_label'] ?? $item['title']) === $column['label']);
                    $sequenceMarks[] = $assessment['average'] ?? null;
                }
            }
            $sheet->fromArray([array_merge([$subject['name']], $sequenceMarks, [$marks->count() ? round($marks->avg(), 2) : null, $subject['coefficient'], round((float) $weighted, 2), $marks->count() ? ($marks->avg() >= 10 ? 'Pass' : 'Needs improvement') : '-'])], null, "A{$row}");
            $row++;
        }
        foreach ([1, 2, 3] as $group) {
            $total = $data['group_totals'][$group] ?? ['weighted_total' => 0, 'average' => null];
            $sheet->fromArray([array_merge(["Group {$group} total"], array_fill(0, count($sequenceHeaders), ''), [$total['average'], '', $total['weighted_total'], ''])], null, "A{$row}");
            $sheet->getStyle("A{$row}:I{$row}")->getFont()->setBold(true);
            $row++;
        }
        foreach (range(1, count($headers)) as $column) $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        $sheet->getStyleByColumnAndRow(1, 5, count($headers), 6)->getFont()->setBold(true);
        $filename = 'annual-report-card-'.preg_replace('/\W+/', '-', strtolower($student->full_name)).'.xlsx';
        return response()->streamDownload(function () use ($book): void { (new Xlsx($book))->save('php://output'); }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function downloadAnnualPdf(Student $student, AcademicYear $year): Response
    {
        $data = $this->buildAnnualData($student, $year);
        $pdf = Pdf::loadView('reports.annual-report-card', ['data' => $data])->setPaper('a4', 'landscape');
        $filename = 'annual-report-card-'.preg_replace('/\\W+/', '-', strtolower($student->full_name)).'.pdf';
        return $pdf->download($filename);
    }

    /**
     * @param array<int, array{minimum:numeric, en:string, fr:string}>|null $configured
     */
    private function remarkFor(?float $average, string $language, ?array $configured = null): string
    {
        if ($average === null) {
            return $language === 'en' ? 'No grades available yet.' : 'Aucune note disponible.';
        }

        $remarks = $configured ?: [
            ['minimum' => 16, 'en' => 'Excellent', 'fr' => 'Excellent'],
            ['minimum' => 14, 'en' => 'Very Good', 'fr' => 'Très bien'],
            ['minimum' => 12, 'en' => 'Good', 'fr' => 'Bien'],
            ['minimum' => 10, 'en' => 'Fair', 'fr' => 'Assez bien'],
            ['minimum' => 8, 'en' => 'Average', 'fr' => 'Moyen'],
            ['minimum' => 6, 'en' => 'Needs Improvement', 'fr' => 'Doit s’améliorer'],
            ['minimum' => 0, 'en' => 'Poor', 'fr' => 'Insuffisant'],
        ];

        usort($remarks, static fn (array $left, array $right): int => (float) $right['minimum'] <=> (float) $left['minimum']);
        foreach ($remarks as $remark) {
            if ($average >= (float) $remark['minimum']) {
                return (string) ($remark[$language] ?? $remark['fr'] ?? $remark['en']);
            }
        }

        return $language === 'en' ? 'Poor' : 'Insuffisant';
    }

    /** @return array<string, string> */
    private function labels(string $language): array
    {
        /** @var array<string, string> $labels */
        $labels = trans('report_card', [], $language);

        return $labels;
    }
}
