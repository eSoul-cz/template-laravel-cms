<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cms;

use App\Domain\Cms\RevisionAuthor;
use App\Domain\Cms\RevisionSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Problems;

final class RevisionAuthorTest extends TestCase
{
    public function test_a_person_reads_as_the_name(): void
    {
        self::assertSame('admin.labels.author.person{name=Jana}', Problems::flat(RevisionAuthor::label('Jana', RevisionSource::Admin, null) ?? self::fail('A person has an author.')));
        self::assertNull(RevisionAuthor::label(null, RevisionSource::System, null));
        self::assertSame('admin.labels.author.person{name=Jana}', Problems::flat(RevisionAuthor::label('Jana', RevisionSource::Admin, 'Claude') ?? self::fail('A person has an author.')), 'the assistant counts only for an assistant revision');
    }

    public function test_an_assistant_revision_reads_user_via_assistant(): void
    {
        self::assertSame('admin.labels.author.viaAssistant{user=Jana,assistant=Claude}', Problems::flat(RevisionAuthor::label('Jana', RevisionSource::Assistant, 'Claude') ?? self::fail('An assistant revision has an author.')));
        self::assertSame('admin.labels.author.viaAssistant{user=Jana,assistant=admin.labels.author.anAssistant}', Problems::flat(RevisionAuthor::label('Jana', RevisionSource::Assistant, null) ?? self::fail('An assistant revision has an author.')));
        self::assertSame('admin.labels.author.viaAssistant{user=Jana,assistant=admin.labels.author.anAssistant}', Problems::flat(RevisionAuthor::label('Jana', RevisionSource::Assistant, '  ') ?? self::fail('An assistant revision has an author.')));
        self::assertSame('admin.labels.author.viaAssistant{user=admin.labels.author.deletedUser,assistant=Claude}', Problems::flat(RevisionAuthor::label(null, RevisionSource::Assistant, 'Claude') ?? self::fail('An assistant revision has an author.')));
    }
}
