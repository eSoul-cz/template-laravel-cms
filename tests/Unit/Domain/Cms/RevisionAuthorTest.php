<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cms;

use App\Domain\Cms\RevisionAuthor;
use App\Domain\Cms\RevisionSource;
use PHPUnit\Framework\TestCase;

final class RevisionAuthorTest extends TestCase
{
    public function test_a_person_reads_as_the_name(): void
    {
        self::assertSame('Jana', RevisionAuthor::label('Jana', RevisionSource::Admin, null));
        self::assertNull(RevisionAuthor::label(null, RevisionSource::System, null));
        self::assertSame('Jana', RevisionAuthor::label('Jana', RevisionSource::Admin, 'Claude'), 'the assistant counts only for an assistant revision');
    }

    public function test_an_assistant_revision_reads_user_via_assistant(): void
    {
        self::assertSame('Jana via Claude', RevisionAuthor::label('Jana', RevisionSource::Assistant, 'Claude'));
        self::assertSame('Jana via an assistant', RevisionAuthor::label('Jana', RevisionSource::Assistant, null));
        self::assertSame('Jana via an assistant', RevisionAuthor::label('Jana', RevisionSource::Assistant, '  '));
        self::assertSame('a deleted user via Claude', RevisionAuthor::label(null, RevisionSource::Assistant, 'Claude'));
    }
}
