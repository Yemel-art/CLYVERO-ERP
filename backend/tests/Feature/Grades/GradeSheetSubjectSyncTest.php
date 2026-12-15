<?php

declare(strict_types=1);

namespace Tests\Feature\Grades;

use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\GradeEntry;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A subject added to a class after a grade sheet was saved must appear in
 * that sheet (exactly once, with no marks) without altering existing marks.
 */
final class GradeSheetSubjectSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_subject_added_to_class_later_joins_existing_grade_sheet_without_touching_marks(): void
    {
        $this->seed();
        $admin = User::query()->whereHas('role', fn ($query) => $query->where('name', 'administrator'))->firstOrFail();
        $year = AcademicYear::query()->where('school_id', $admin->school_id)->where('status', 'active')->firstOrFail();
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'education_system' => 'secondary_general',
            'name' => 'Form 3 Sync',
            'grade_level' => 'Form 3',
            'cycle' => 'first_cycle',
            'language' => 'en',
            'capacity' => 40,
            'is_active' => true,
        ]);
        $term = Term::query()->create([
            'academic_year_id' => $year->id,
            'name' => 'First Term',
            'sequence' => 1,
            'start_date' => $year->start_date,
            'end_date' => $year->start_date->copy()->addMonths(3),
            'status' => Term::STATUS_ACTIVE,
        ]);
        $students = Student::factory()->count(2)->create([
            'school_id' => $admin->school_id,
            'academic_year_id' => $year->id,
            'class_id' => $class->id,
        ]);
        $makeSubject = fn (string $name, string $code) => Subject::query()->create([
            'school_id' => $admin->school_id,
            'name' => $name,
            'code' => $code,
            'coefficient' => 2,
            'color' => '#2563EB',
            'education_system' => 'secondary_general',
            'is_active' => true,
        ]);
        /** @var Collection<int, Subject> $subjects */
        $subjects = collect([
            $makeSubject('Mathematics', 'SYMATH'),
            $makeSubject('English', 'SYENG'),
            $makeSubject('Biology', 'SYBIO'),
            $makeSubject('Physics', 'SYPHY'),
        ]);
        $chemistry = $makeSubject('Chemistry', 'SYCHEM');
        Sanctum::actingAs($admin, ['*']);

        // 1-2. Assign four subjects to the class.
        foreach ($subjects as $subject) {
            $this->postJson("/api/v1/academic/classes/{$class->id}/subjects", ['subject_id' => $subject->id])->assertOk();
        }

        // 3-4. Create and save a grade sheet with marks for the four subjects.
        $this->postJson('/api/v1/grades/grade-sheets', [
            'term_id' => $term->id,
            'class_id' => $class->id,
            'title' => 'Sequence 1',
            'type' => 'sequence',
            'date' => $year->start_date->copy()->addMonth()->toDateString(),
            'max_score' => 20,
            'weight' => 1,
            'subjects' => $subjects->values()->map(fn (Subject $subject, int $i) => [
                'subject_id' => $subject->id,
                'entries' => $students->values()->map(fn (Student $student, int $j) => [
                    'student_id' => $student->id,
                    'score' => 10 + $i + $j,
                ])->all(),
            ])->all(),
        ])->assertCreated();
        $sheetId = (string) Assessment::query()->value('grade_sheet_id');
        $this->postJson("/api/v1/grades/grade-sheets/{$sheetId}/publish")->assertOk();

        $marksBefore = $this->marksSnapshot();
        $assessmentsBefore = Assessment::query()->orderBy('id')->get(['id', 'subject_id', 'status', 'title', 'max_score', 'weight'])->toArray();
        $this->assertCount(8, $marksBefore);

        // 5-6. Add a fifth subject to the class.
        $this->postJson("/api/v1/academic/classes/{$class->id}/subjects", ['subject_id' => $chemistry->id])->assertOk();

        // 7-9. Open the sheet: Chemistry now appears, with no marks.
        $sheet = $this->fetchSheet($class, $term, $sheetId);
        $subjectIds = collect($sheet['subjects'])->pluck('id');
        $this->assertCount(5, $subjectIds);
        $this->assertSame(1, $subjectIds->filter(fn ($id) => $id === $chemistry->id)->count());
        foreach ($sheet['students'] as $student) {
            $this->assertNull($student['scores'][$chemistry->id]);
        }

        // 10. Original subjects, assessments and marks are intact.
        $this->assertSame($marksBefore, $this->marksSnapshot(exceptSubject: $chemistry->id));
        $this->assertSame(
            $assessmentsBefore,
            Assessment::query()->where('subject_id', '!=', $chemistry->id)->orderBy('id')
                ->get(['id', 'subject_id', 'status', 'title', 'max_score', 'weight'])->toArray(),
        );
        $chemAssessment = Assessment::query()->where('subject_id', $chemistry->id)->sole();
        $this->assertSame($sheetId, $chemAssessment->grade_sheet_id);
        $this->assertSame(Assessment::STATUS_DRAFT, $chemAssessment->status);
        $this->assertSame(0, GradeEntry::query()->where('assessment_id', $chemAssessment->id)->whereNotNull('score')->count());

        // Opening repeatedly never inserts the subject twice (idempotent).
        $this->fetchSheet($class, $term, $sheetId);
        $this->fetchSheet($class, $term, $sheetId);
        $this->assertSame(5, Assessment::query()->where('grade_sheet_id', $sheetId)->count());
        $this->assertSame(10, GradeEntry::query()->count());

        // 11. Save the modified sheet: one correction, one Chemistry mark, other Chemistry cell left blank.
        $mathAssessmentId = collect($sheet['subjects'])->firstWhere('id', $subjects[0]->id)['assessment_id'];
        $chemAssessmentId = collect($sheet['subjects'])->firstWhere('id', $chemistry->id)['assessment_id'];
        $this->putJson("/api/v1/grades/grade-sheets/{$sheetId}", ['scores' => [
            ['assessment_id' => $mathAssessmentId, 'student_id' => $students[0]->id, 'score' => 15],
            ['assessment_id' => $chemAssessmentId, 'student_id' => $students[0]->id, 'score' => 12],
        ]])->assertOk();

        // 12. Reopen: Chemistry still present exactly once; untouched marks unchanged.
        $sheet = $this->fetchSheet($class, $term, $sheetId);
        $this->assertCount(5, $sheet['subjects']);
        $this->assertSame(1, collect($sheet['subjects'])->where('id', $chemistry->id)->count());
        $byStudent = collect($sheet['students'])->keyBy('id');
        $this->assertEquals(12.0, $byStudent[$students[0]->id]['scores'][$chemistry->id]);
        $this->assertNull($byStudent[$students[1]->id]['scores'][$chemistry->id]);
        $this->assertEquals(15.0, $byStudent[$students[0]->id]['scores'][$subjects[0]->id]);
        $expected = $marksBefore;
        $expected[$mathAssessmentId.':'.$students[0]->id] = '15.00';
        $actual = $this->marksSnapshot(exceptSubject: $chemistry->id);
        $this->assertEquals(array_map('floatval', $expected), array_map('floatval', $actual));

        // 13. The report card lists Chemistry; it has no average until marks are published.
        $report = $this->getJson("/api/v1/grades/students/{$students[0]->id}/terms/{$term->id}/report")
            ->assertOk()->json('data.report.subjects');
        $chemRow = collect($report)->firstWhere('subject_id', $chemistry->id);
        $this->assertNotNull($chemRow);
        $this->assertNull($chemRow['average']);
        $this->assertNotNull(collect($report)->firstWhere('subject_id', $subjects[1]->id)['average']);

        // Removing a subject from the class keeps its historical marks.
        $physicsAssessment = Assessment::query()->where('subject_id', $subjects[3]->id)->sole();
        $this->deleteJson("/api/v1/academic/classes/{$class->id}/subjects/{$subjects[3]->id}")->assertOk();
        $this->fetchSheet($class, $term, $sheetId);
        $this->assertNotNull(Assessment::query()->find($physicsAssessment->id));
        $this->assertSame(2, GradeEntry::query()->where('assessment_id', $physicsAssessment->id)->whereNotNull('score')->count());
        $this->assertSame(5, Assessment::query()->where('grade_sheet_id', $sheetId)->count());
    }

    /** @return array<string, mixed> */
    private function fetchSheet(SchoolClass $class, Term $term, string $sheetId): array
    {
        $sheets = $this->getJson("/api/v1/grades/grade-sheets?class_id={$class->id}&term_id={$term->id}")
            ->assertOk()->json('data');
        $sheet = collect($sheets)->firstWhere('id', $sheetId);
        $this->assertNotNull($sheet);
        return $sheet;
    }

    /** @return array<string, string|null> keyed by "assessment:student" */
    private function marksSnapshot(?string $exceptSubject = null): array
    {
        return GradeEntry::query()
            ->join('assessments', 'assessments.id', '=', 'grade_entries.assessment_id')
            ->when($exceptSubject, fn ($q) => $q->where('assessments.subject_id', '!=', $exceptSubject))
            ->orderBy('grade_entries.assessment_id')->orderBy('grade_entries.student_id')
            ->get(['grade_entries.assessment_id', 'grade_entries.student_id', 'grade_entries.score'])
            ->mapWithKeys(fn ($row) => [$row->assessment_id.':'.$row->student_id => $row->score === null ? null : (string) $row->score])
            ->all();
    }
}
