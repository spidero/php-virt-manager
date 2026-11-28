<?php

use PHPUnit\Framework\TestCase;

final class LdapAuthTest extends TestCase
{
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['ldap_group_roles', 'ldap_default_role'] as $name) {
            $this->saved[$name] = $GLOBALS[$name];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $GLOBALS[$name] = $value;
        }
    }

    public function testFilterEscapesUsernameAndDn(): void
    {
        $this->assertSame('(uid=jan)', ldapauth_filter('(uid={username})', 'jan'));
        $this->assertSame('(uid=\2a\29\28uid=\5c\00)', ldapauth_filter('(uid={username})', "*)(uid=\\\0"));
        $this->assertSame('(|(member=cn=a\28b\29,dc=x)(memberUid=ola))',
            ldapauth_filter('(|(member={dn})(memberUid={username}))', 'ola', 'cn=a(b),dc=x'));
        if (function_exists('ldap_escape')) {
            $value = "a*b(c)d\\e\0";
            $this->assertSame(ldap_escape($value, '', LDAP_ESCAPE_FILTER), ldapauth_escape($value));
        }
    }

    public function testRoleFromGroupsFirstMatchWins(): void
    {
        $GLOBALS['ldap_group_roles'] = [
            'cn=pvm-admins,ou=groups,dc=example,dc=com' => 'admin',
            'cn=pvm-ops,ou=groups,dc=example,dc=com'    => 'operator',
            'cn=broken,dc=example,dc=com'               => 'root',
        ];
        $GLOBALS['ldap_default_role'] = '';
        $this->assertSame('operator', ldapauth_role(['CN=pvm-ops, OU=Groups, DC=example, DC=com'], 'admin'),
            'DN case and spaces do not matter, the mapping overrides the stored role');
        $this->assertSame('admin', ldapauth_role(['cn=pvm-ops,ou=groups,dc=example,dc=com', 'cn=pvm-admins,ou=groups,dc=example,dc=com']));
        $this->assertNull(ldapauth_role(['cn=other,dc=example,dc=com'], 'admin'), 'no matching group = no access');
        $this->assertNull(ldapauth_role(['cn=broken,dc=example,dc=com']), 'unknown roles are ignored');
        $GLOBALS['ldap_default_role'] = 'viewer';
        $this->assertSame('viewer', ldapauth_role([], 'admin'));
    }

    public function testRoleWithoutMappingKeepsStoredRole(): void
    {
        $GLOBALS['ldap_group_roles'] = [];
        $GLOBALS['ldap_default_role'] = 'user';
        $this->assertSame('operator', ldapauth_role(['cn=x'], 'operator'));
        $this->assertSame('user', ldapauth_role([]));
        $GLOBALS['ldap_default_role'] = 'nonsense';
        $this->assertNull(ldapauth_role([]));
    }

    public function testEntryValues(): void
    {
        $entry = ['dn' => 'uid=a', 'memberof' => ['count' => 2, 0 => 'cn=g1', 1 => 'cn=g2'], 0 => 'memberof', 'count' => 1];
        $this->assertSame(['cn=g1', 'cn=g2'], ldapauth_entry_values($entry, 'memberOf'));
        $this->assertSame([], ldapauth_entry_values($entry, 'missing'));
    }

    public function testEmptyPasswordAndBadNamesNeverReachTheServer(): void
    {
        $this->assertSame(['status' => 'invalid'], ldapauth_login('jan', ''));
        $this->assertSame(['status' => 'invalid'], ldapauth_login('a*)(uid=b', 'secret'));
    }

    public function testSyncCreatesAndUpdatesAccounts(): void
    {
        $GLOBALS['ldap_group_roles'] = ['cn=ops,dc=x' => 'operator'];
        $GLOBALS['ldap_default_role'] = '';
        $this->assertNull(ldapauth_sync_user('ldap-nobody', ['cn=other,dc=x']));
        $this->assertNull(user_find_by_name('ldap-nobody'), 'no account without a role');

        $account = ldapauth_sync_user('ldap-ops', ['cn=ops,dc=x']);
        $this->assertSame('operator', $account['role']);
        $this->assertSame('ldap', $account['auth_source']);
        $this->assertFalse(password_verify('', $account['password_hash']));

        $GLOBALS['ldap_group_roles'] = ['cn=admins,dc=x' => 'admin'];
        $this->assertSame('admin', ldapauth_sync_user('ldap-ops', ['cn=admins,dc=x'])['role']);
        $this->assertSame('admin', user_find_by_name('ldap-ops')['role']);
    }

    public function testSetPasswordMakesAccountLocal(): void
    {
        $id = user_create('ldap-local', '', 'viewer', 'ldap');
        user_set_password('ldap-local', password_hash('new-pass-1', PASSWORD_DEFAULT));
        $this->assertSame('local', user_find($id)['auth_source']);
    }

    public function testInvalidAuthSourceIsRejectedByDatabase(): void
    {
        $this->expectException(PDOException::class);
        user_create('bad-source', 'x', 'viewer', 'kerberos');
    }
}
