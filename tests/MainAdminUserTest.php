<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/functions.php';

final class MainAdminUserTest extends TestCase
{
    public function testOnlyTheUserLineChanges(): void
    {
        $php = "<?php\nreturn [\n    'admin_user' => 'ancien',\n    'admin_password' => 'x',\n];\n";
        $this->assertSame(str_replace('ancien', 'nouveau', $php), tenant_php_with_admin_user($php, 'nouveau'));
        $this->assertNull(tenant_php_with_admin_user("<?php\nreturn [];\n", 'nouveau'));
    }
}
