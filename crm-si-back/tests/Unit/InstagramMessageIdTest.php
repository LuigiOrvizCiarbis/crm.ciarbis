<?php

namespace Tests\Unit;

use App\Support\InstagramMessageId;
use PHPUnit\Framework\TestCase;

class InstagramMessageIdTest extends TestCase
{
    /** Par real de prod: la Send API devolvió OLD_MID y el echo llegó con NEW_MID. */
    private const OLD_MID = 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDc4MDkyMDM1NjM5OjM0MDI4MjM2Njg0MTcxMDMwMTI0NDI2MDM4OTAzODYxOTg2ODUzNTozMzEzOTI2OTYwOTM0MDYwNzA2MjQ0MDY2MzU4Mjc2OTE1MgZDZD';

    private const NEW_MID = 'bmV3X2lnX2RtX2l0ZAW06MTpJR01lc3NhZA2VJRDoxNzg0MTQ3ODA5MjAzNTYzOTozNDAyODIzNjY4NDE3MTAzMDEyNDQyNjAzODkwMzg2MTk4Njg1MzU6MzMxMzkyNjk2MDkzNDA2MDcwNjI0NDA2NjM1ODI3NjkxNTIZD';

    public function test_old_prefix_mid_aliases_to_new_prefix(): void
    {
        $this->assertSame([self::OLD_MID, self::NEW_MID], InstagramMessageId::aliases(self::OLD_MID));
    }

    public function test_new_prefix_mid_aliases_to_old_prefix(): void
    {
        $this->assertSame([self::NEW_MID, self::OLD_MID], InstagramMessageId::aliases(self::NEW_MID));
    }

    public function test_unknown_formats_have_no_aliases(): void
    {
        $this->assertSame(['mid_dup'], InstagramMessageId::aliases('mid_dup'));
        $this->assertSame(['m_abc123'], InstagramMessageId::aliases('m_abc123'));
        $this->assertSame(['ZZZZ'], InstagramMessageId::aliases('ZZZZ'));
    }
}
