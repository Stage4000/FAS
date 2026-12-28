"""Source-only release guidance contract; no real host, credentials or deployment."""
from pathlib import Path
import re
import subprocess

root=Path(__file__).resolve().parents[1]
guide=root/'DEPLOYMENT.md'


def git(*args):
    return subprocess.run(['git',*args],cwd=root,check=True,capture_output=True,
                          text=True,timeout=10).stdout


def check_guide(text):
    normalized=' '.join(text.split())
    def require(phrase):
        assert ' '.join(phrase.split()) in normalized,phrase

    for phrase in (
        'does not establish that deployment is manual or automatic',
        'src/config/config.example.php',
        'database/schema.sqlite.sql',
        'database/flipandstrip.db` and `src/config/config.php` are ignored',
        'Git ignore rules do not protect data',
        'Index flags are not a backup',
        'verified absent database path',
        'If it detects\n   an existing file, abort',
        'Do not run the initializer as an upgrade or migration.',
        'Do not grant broad recursive or world',
        'Unknown coupling, target identity, preimage, backup or rollback is a stop',
        'any external\n  Git/Plesk hook',
        'Preserve existing blog/manual routes',
        'actual metered hosting quota headroom',
        'filesystem bytes/inodes',
        'transaction-consistent backup method',
        'An ordinary copy of a database while it is being written is not a verified',
        'restoring\n  a disposable isolated copy, checking integrity and foreign keys',
        'A historical successful restore',
        'preserve live writes',
        'A source rollback',
        'must not reset data, resurrect withdrawn content, or replay historical',
        'exact intended target and reviewed files',
        'does not assume a deployment command',
        'mock providers',
        'Do not infer real delivery',
        'Verify actual ownership, cutoff',
        'Do not schedule, start, stop, resend or replay jobs',
        'Do not drop a ledger',
        'restore over newer\nwrites',
    ):
        require(phrase)
    sections=re.split(r'^##\s+',text,flags=re.M)
    commands=[]
    for section in sections:
        heading=section.splitlines()[0] if section.splitlines() else ''
        for language,code in re.findall(r'^[ \t]*```([^\n`]*)\n(.*?)^[ \t]*```[ \t]*$',section,re.S|re.M):
            assert language.strip() in ('sh','bash','shell'),'Unexpected code block'
            # Only the two explicit commands for a verified empty install.
            assert heading=='New isolated installation only','Command outside fresh install'
            commands.extend(line.strip() for line in code.splitlines() if line.strip())
    assert commands==['php database/init-sqlite.php','php admin/init-admin.php'],commands
    assert 'will not be overwritten' not in text.lower()
    assert 'will be preserved' not in text.lower()
    assert 'can safely pull' not in text.lower()
    assert 'chmod 666' not in text.lower()


# Match the source claim against the Git index, not against a serving host.
paths=['src/config/config.php','database/flipandstrip.db',
       'src/config/config.example.php','database/schema.sqlite.sql',
       'database/init-sqlite.php','admin/init-admin.php']
tracked=set(git('ls-files','--',*paths).splitlines())
assert tracked==set(paths[2:]),tracked
assert set(git('check-ignore','--no-index',*paths[:2]).splitlines())==set(paths[:2])
database=(root/'src/config/Database.php').read_text()
assert "require __DIR__ . '/config.php'" in database and "$dbConfig['path']" in database
initializer=(root/'database/init-sqlite.php').read_text()
assert 'This will DELETE all existing data!' in initializer and 'unlink($dbPath)' in initializer
admin=(root/'admin/init-admin.php').read_text()
assert "PHP_SAPI !== 'cli'" in admin
text=guide.read_text()
for key in ('FAS_INITIAL_ADMIN_USERNAME','FAS_INITIAL_ADMIN_EMAIL','FAS_INITIAL_ADMIN_PASSWORD'):
    assert key in admin and key in text
for rel in re.findall(r'\]\((docs/[^)]+)\)',text):
    assert (root/rel).is_file(),rel

check_guide(text)
# Independent negative controls prohibit reinstating the risky guidance or
# dropping one of the operative release safeguards, without any actual action.
mutations=[
    text+'\n\n```sh\ngit pull origin main\n```\n',
    text.replace('php admin/init-admin.php','chmod 666 database/flipandstrip.db'),
    text.replace('Unknown coupling, target identity, preimage, backup or rollback is a stop',
                 'Unknown target identity is acceptable'),
    text.replace('transaction-consistent backup method','ordinary live file copy'),
    text.replace('must not reset data, resurrect withdrawn content, or replay historical',
                 'may reset data and replay historical'),
    text.replace('The initializer can prompt to **delete** an existing database. If it detects\n   an existing file, abort;',
                 'The initializer can recreate an existing database; continue;'),
    text+'\nYour database will not be overwritten.\n',
]
for mutated in mutations:
    try:
        check_guide(mutated)
    except AssertionError:
        pass
    else:
        raise AssertionError('Unsafe deployment guidance was accepted')
print('PASS deployment source, protected-file metadata, new-install-only commands and seven unsafe-guidance negative controls; no deployment or hosting access.')
