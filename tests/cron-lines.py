"""Check that an upgrade leaves one crontab line per installation, without touching a real crontab."""
import pathlib
import re
import subprocess
import tempfile
import unittest
import unittest.mock

SCRIPT = (pathlib.Path(__file__).resolve().parents[1] / 'bin/upgrade.sh').read_text()
FUNCTIONS = '\n'.join(re.search(r'^' + name + r'\(\) \{.*?^\}', SCRIPT, re.M | re.S).group()
                      for name in ('read_crontab', 'cron_lines', 'one_cron_line'))
APP = '/var/www/smart-connect'
LINE = f'* * * * * {APP}/cron.sh >> {APP}/data/logs/crunz.log 2>&1'
HEAD = 'MAILTO=""\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n'
STUB = """
web_user=www-data
say() { echo "$1: $2"; }; fail() { echo "fail: $1"; }; log_action() { echo "log: $1"; }
crontab() {
    if [ "$3" = -l ]; then [ ! -e "$DIR/unreadable-$2" ] || { echo "cannot open" >&2; return 1; }; [ -s "$DIR/$2" ] || { echo "no crontab for $2" >&2; return 1; }; cat "$DIR/$2"
    elif [ -e "$DIR/refuse-$2" ]; then return 1
    else cat >"$DIR/new"; mv "$DIR/new" "$DIR/$2"; fi
}
"""
OTHERS = '\n'.join([
    '@reboot /usr/local/bin/backup.sh',
    '# * * * * * /var/www/smart-connect/cron.sh',
    '@reboot /var/www/smart-connect/cron.sh',
    '* * * * * cd /var/www/lab && ./cron.sh',
    '* * * * * cd /var/www/smart-connect-training && ./cron.sh',
    '0 1 * * * cd /var/www/smart-connect && ./vendor/bin/crunz schedule:run --task 3',
    '* * * * * /var/www/smart-connect2/cron.sh >> /tmp/log 2>&1',
    '0 2 * * * /usr/local/bin/smart-connect-backup.sh >/dev/null 2>&1',
])


class CronLines(unittest.TestCase):
    def upgrade(self, root='', web='', refuse=None, unreadable=None, user='www-data'):
        with tempfile.TemporaryDirectory() as folder:
            path = pathlib.Path(folder)
            for name, text in (('root', root), ('www-data', web)):
                (path / name).write_text(text + '\n' if text else '')
            if refuse:
                (path / f'refuse-{refuse}').touch()
            if unreadable:
                (path / f'unreadable-{unreadable}').touch()
            result = subprocess.run(['bash', '-c', f'set -o pipefail\nDIR={folder}\n{STUB}{FUNCTIONS}\nweb_user={user}\none_cron_line {APP}'],
                                    capture_output=True, text=True, timeout=20)
            self.assertEqual(result.stderr, '')
            return (result.returncode, (path / 'root').read_text().strip('\n'),
                    (path / 'www-data').read_text().strip('\n'), result.stdout)

    def test_a_new_install_gets_one_line(self):
        self.assertEqual(self.upgrade()[:3], (0, '', HEAD + '\n' + LINE))

    def test_nothing_changes_when_it_is_right(self):
        code, root, web, said = self.upgrade(OTHERS, HEAD + '\n' + LINE)
        self.assertEqual((code, root, web), (0, OTHERS, HEAD + '\n' + LINE))
        self.assertEqual(said.count('\n'), 1, said)

    def test_the_second_line_in_the_crontab_of_root_goes(self):
        for old in [f'* * * * * {APP}/cron.sh >> {APP}/logs/cron.log 2>&1', f'* * * * * cd {APP}/ && ./cron.sh',
                    f'*/5 * * * *\tcd {APP} && ./vendor/bin/crunz schedule:run > /dev/null 2>&1',
                    f'* * * * * cd {APP} && php vendor/bin/crunz schedule:run',
                    f'* * * * * cd {APP} && /usr/bin/php8.4 vendor/bin/crunz schedule:run',
                    f'* * * * * /bin/bash {APP}/cron.sh']:
            with self.subTest(old=old):
                code, root, web, said = self.upgrade(OTHERS + '\n' + old, HEAD + '\n' + LINE)
                self.assertEqual((code, root, web), (0, OTHERS, HEAD + '\n' + LINE))
                self.assertIn('log: Removed from root\'s crontab: ' + old, said)
                self.assertNotIn('warning', said)

    def test_the_web_user_has_one_line_that_starts_cron_sh(self):
        for old in [f'* * * * * cd {APP} && ./vendor/bin/crunz schedule:run', LINE + '\n' + LINE,
                    f'* * * * * cd {APP} && ./vendor/bin/crunz schedule:run\n' + LINE]:
            with self.subTest(old=old):
                self.assertEqual(self.upgrade('', OTHERS + '\n' + old)[:3], (0, '', OTHERS + '\n' + LINE))

    def test_a_line_that_is_switched_off_does_not_count(self):
        self.assertEqual(self.upgrade('', '#' + LINE)[2], '#' + LINE + '\n' + LINE)

    def test_the_line_of_root_stays_when_the_other_cannot_be_saved(self):
        code, root, _, said = self.upgrade(LINE, '', refuse='www-data')
        self.assertEqual((code, root), (1, LINE))
        self.assertIn('fail:', said)

    def test_a_crontab_that_cannot_be_read_is_not_replaced(self):
        code, root, web, said = self.upgrade(LINE, OTHERS, unreadable='www-data')
        self.assertEqual((code, root, web), (1, LINE, OTHERS))
        self.assertIn('fail:', said)
        code, root, web, said = self.upgrade(LINE, LINE, unreadable='root')
        self.assertEqual((code, root, web), (0, LINE, LINE))
        self.assertIn('warning:', said)

    def test_a_crontab_of_root_that_cannot_be_saved_is_reported(self):
        code, root, web, said = self.upgrade(LINE, LINE, refuse='root')
        self.assertEqual((code, root, web), (0, LINE, LINE))
        self.assertIn('More than one line', said)

    def test_a_line_of_root_written_another_way_stays_and_is_named(self):
        for odd in [f'* * * * * flock -n /tmp/x {APP}/cron.sh', f'* * * * * {APP}/cron.sh && /usr/local/bin/mine',
                    f'* * * * * cd {APP}; ./cron.sh', f'* * * * * cd "{APP}" && ./cron.sh']:
            with self.subTest(odd=odd):
                code, root, _, said = self.upgrade(odd, LINE)
                self.assertEqual((code, root), (0, odd))
                self.assertIn('More than one line', said)
                self.assertIn(odd, said)

    def test_a_line_of_the_web_user_written_another_way_is_enough(self):
        for odd in [f'* * * * * {APP}/cron.sh &>/dev/null', f'* * * * * flock -n /tmp/x {APP}/cron.sh']:
            with self.subTest(odd=odd):
                code, root, web, said = self.upgrade(LINE, odd)
                self.assertEqual((code, root, web), (0, '', odd))
                self.assertNotIn('warning', said)

    def test_the_line_stays_when_root_is_the_web_user(self):
        self.assertEqual(self.upgrade(LINE, user='root')[:2], (0, LINE))

    def test_a_dot_in_the_path_is_only_a_dot(self):
        other = LINE.replace(APP, '/var/www/smartXconnect')
        with unittest.mock.patch.dict(globals(), APP='/var/www/smart.connect'):
            self.assertEqual(self.upgrade(other)[1], other)


if __name__ == '__main__':
    unittest.main()
