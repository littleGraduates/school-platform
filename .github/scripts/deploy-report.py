#!/usr/bin/env python3
"""After a failed deployment, say why it stopped. Reads cPanel only, changes nothing.

The host keeps its logs private and this repository's job logs may be public, so
only lines that name the failure are printed, without quoted values or traces.
"""
import json
import os
import re
import sys
import urllib.parse
import urllib.request

REASON = re.compile(r'^(Deploying |PHP (Fatal|Parse) error|Uncaught |Migration incomplete|Missing migration|'
                    r'rsync(:| error)|mkdir:|mv:|cp:|.*(No space left|quota exceeded|command not found))', re.I)


def reasons(log):
    """The lines that explain a failure, with quoted values and home paths hidden."""
    found = []
    for line in log.splitlines():
        if REASON.match(line):
            line = re.sub(r"'[^']*'|\"[^\"]*\"", '(hidden)', line)
            found.append(re.sub(r'/home\d*/[^/\s]+', '~', line)[:300])
    return found[-8:]


def report(call, home, revision):
    tasks = [t for t in call('VersionControlDeployment/retrieve', {}) or []
             if str(t.get('repository_root', '')).endswith('/MontessoriTraineeTeacher')]
    if tasks:
        latest = max(tasks, key=lambda t: int(t.get('deploy_id') or 0))
        times = latest.get('timestamps') or {}
        print('cPanel task: ' + (', '.join(f'{k} at {v}' for k, v in sorted(times.items())) or 'no times given'))
    else:
        print('cPanel lists no deployment task for this repository.')

    logs = home + '/mtt-deploy-logs'
    names = [f.get('file', '') for f in call('Fileman/list_files', {'dir': logs, 'show_hidden': 1}) or []]
    if '.deploy-lock' in names:
        print('A deployment lock is in place, so new deployments stop at once.')
    runs = sorted(n for n in names if re.match(r'\d+-[0-9a-f]{40}-', n) and revision in n)
    if not runs:
        print('The deployment script never started for this revision.')
        return
    log = call('Fileman/get_file_content', {'dir': f'{logs}/{runs[-1]}', 'file': 'deploy.log'}) or {}
    for line in reasons(str(log.get('content', ''))) or ['The log names no known failure.']:
        print(line)


def main():
    host, user, token = (os.environ[k] for k in ('CPANEL_HOST_CLEAN', 'CPANEL_USER', 'CPANEL_TOKEN'))

    def call(function, params):
        request = urllib.request.Request(f'https://{host}:2083/execute/{function}?{urllib.parse.urlencode(params)}',
            headers={'Authorization': f'cpanel {user}:{token}', 'Accept': 'application/json',
                     'User-Agent': 'Mozilla/5.0 MTT-Deploy-ReadOnly'})
        try:
            with urllib.request.urlopen(request, timeout=60) as response:
                return json.load(response).get('data')
        except (OSError, ValueError) as error:
            print(f'{function} did not answer ({type(error).__name__}).')
            return None

    report(call, f'/home/{user}', os.environ['EXPECTED_SHA'])


if __name__ == '__main__':
    sys.exit(main())
