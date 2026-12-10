<?php

namespace Tests\Feature;

use App\Models\SchoolStudent;

/** Student registration and the matching rules (intent/32 decisions 21, 22, 32). */
class RegistrationTest extends IntakeTestCase
{
    public function test_a_new_student_gets_a_dmz_id(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['(713) 555-0101'])
            ->assertOk()->assertJsonPath('match', 'new')->assertJsonPath('possible_duplicate', false)->json('dmz_student_id');
        $this->assertMatchesRegularExpression('/^dmz_[0-9a-z]{26}$/', $id);

        // The same login again: same ID, not a duplicate.
        $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->assertJsonPath('dmz_student_id', $id)->assertJsonPath('possible_duplicate', false);
    }

    public function test_all_four_fields_the_same_is_the_same_person(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['713-555-0101'])->json('dmz_student_id');
        // Another login, case and spacing and phone format differ.
        $this->register(11, '  dana ', 'REYES', 'Dana@Example.com', ['+1 713 555 0101'])
            ->assertJsonPath('dmz_student_id', $id)->assertJsonPath('match', 'known')->assertJsonPath('possible_duplicate', true);
        $this->assertNotNull(SchoolStudent::where('lms_user_id', 11)->value('possible_duplicate_at'));
    }

    public function test_names_and_phone_the_same_with_a_different_email_is_the_same_person(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        $this->register(11, 'Dana', 'Reyes', 'dana.new@example.com', ['7135550101'])->assertJsonPath('dmz_student_id', $id);
    }

    public function test_a_match_across_schools_is_one_person(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        [, $keyId, $secret] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'], [$keyId, $secret])
            ->assertJsonPath('dmz_student_id', $id)->assertJsonPath('match', 'known');
    }

    public function test_no_match_without_the_phone_or_with_another_name(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        // Same email and names but a different phone: not the rules.
        $this->assertNotSame($id, $this->register(11, 'Dana', 'Reyes', 'dana@example.com', ['8135550101'])->json('dmz_student_id'));
        // Same phone, another first name.
        $this->assertNotSame($id, $this->register(12, 'Dan', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id'));
        // No phone at all: never matched.
        $this->assertNotSame($id, $this->register(13, 'Dana', 'Reyes', 'dana@example.com')->json('dmz_student_id'));
    }

    public function test_any_of_several_phones_matches(): void
    {
        $id = $this->register(10, 'Dana', 'Reyes', null, ['7135550101', '8325550199'])->json('dmz_student_id');
        $this->register(11, 'Dana', 'Reyes', null, ['832.555.0199'])->assertJsonPath('dmz_student_id', $id);
    }

    public function test_logins_of_one_linked_account_are_one_person_and_not_duplicates(): void
    {
        $link = '01linktest0000000000000001';
        // No phone: name and email alone never match (decision 32), so only the link joins them.
        $send = fn (int $user, ?string $link, array $others = [], ?array $key = null) => $this->signed('POST', '/v1/students/register', [
            'format_version' => '1', 'lms_user_id' => $user, 'first_name' => 'Dana', 'last_name' => 'Reyes', 'email' => 'dana@example.com',
            'phones' => [], 'account_link' => $link, 'linked_logins' => $others,
        ], $key[0] ?? null, $key[1] ?? null);
        [, $k2, $s2] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        [, $k3, $s3] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz03', 'Third School');

        // The first school's login registered before the schools were conjoined.
        $id = $send(10, null)->json('dmz_student_id');
        // The second school's new linked row arrives before the first's link: found through its other login.
        $send(20, $link, [['school_uid' => '01abcdefghjkmnpqrstvwxyz01', 'lms_user_id' => 10]], [$k2, $s2])
            ->assertJsonPath('dmz_student_id', $id)->assertJsonPath('possible_duplicate', false);
        $send(10, $link, [['school_uid' => '01abcdefghjkmnpqrstvwxyz02', 'lms_user_id' => 20]])->assertJsonPath('possible_duplicate', false);
        // A third row: found by the link.
        $send(30, $link, [], [$k3, $s3])->assertJsonPath('dmz_student_id', $id)->assertJsonPath('possible_duplicate', false);
        $this->assertSame(0, SchoolStudent::whereNotNull('possible_duplicate_at')->count());
        $this->assertSame(3, SchoolStudent::where('account_link', $link)->count());

        // Without a link the same details are still a new person (the rules are unchanged).
        $this->assertNotSame($id, $send(40, null, [], [$k3, $s3])->json('dmz_student_id'));
    }
}
