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
                    r'Deployment lock exists|Existing MTT docroot|Live config missing|Logs must be|'
                    r'Build completed with exit code|(fatal|error|bash|/bin/bash|git|rsync|mkdir|rmdir|mv|cp|php):|rsync error|'
                    r'.*(No space left|quota exceeded|command not found|Permission denied|No such file))', re.I)


def clean(line):
    """Hide quoted values, home paths and email addresses."""
    line = re.sub(r"'[^']*'|\"[^\"]*\"", '(hidden)', line)
    line = re.sub(r'\S+@\S+', '(hidden)', line)
    return re.sub(r'/home\d*/[^/\s]+', '~', line)[:300]


def reasons(log):
    """The lines that explain a failure, with private values hidden."""
    found = []
    for line in log.splitlines():
        if REASON.match(line):
            found.append(clean(line))
    return found[-8:]


def when(task):
    times = [float(t) for t in (task.get('timestamps') or {}).values() if re.fullmatch(r'[\d.]+', str(t))]
    return max(times, default=0)


def report(call, home, revision):
    tasks = sorted((t for t in call('VersionControlDeployment/retrieve', {}) or []
                    if str(t.get('repository_root', '')).endswith('/MontessoriTraineeTeacher')), key=when)
    print(f'cPanel lists {len(tasks)} deployment tasks for this repository, newest last:')
    for task in tasks[-4:]:
        state = task.get('repository_state') or {}
        times = task.get('timestamps') or {}
        print('  ' + str(state.get('identifier') or 'unknown revision')[:7] + ': '
              + (', '.join(f'{k} at {v}' for k, v in sorted(times.items())) or 'no times given'))
    if tasks:
        folder, _, name = str(tasks[-1].get('log_path') or '').rpartition('/')
        show('cPanel log of the newest task', call('Fileman/get_file_content', {'dir': folder, 'file': name}) if name else None)

    logs = home + '/mtt-deploy-logs'
    listing = call('Fileman/list_files', {'dir': logs, 'show_hidden': 1})
    if listing is None:
        print('The deployment logs could not be listed.')
        return
    names = [f.get('file', '') for f in listing]
    print('A deployment lock is in place, so new deployments stop at once.' if '.deploy-lock' in names
          else 'No deployment lock is in place.')
    runs = sorted(n for n in names if re.match(r'\d+-[0-9a-f]{40}-', n))
    print('Newest runs of the deployment script: ' + (', '.join(n[:18] for n in runs[-4:]) or 'none'))
    if not any(revision in n for n in runs):
        print('The deployment script never started for this revision.')
    if runs:
        show('Log of the newest run', call('Fileman/get_file_content', {'dir': f'{logs}/{runs[-1]}', 'file': 'deploy.log'}))


def show(title, file):
    if file is None:
        print(title + ': could not be read.')
        return
    print(title + ':')
    for line in reasons(str(file.get('content', ''))) or ['names no known failure.']:
        print('  ' + line)


def main():
    host, user, token = (os.environ[k] for k in ('CPANEL_HOST_CLEAN', 'CPANEL_USER', 'CPANEL_TOKEN'))

    def call(function, params):
        request = urllib.request.Request(f'https://{host}:2083/execute/{function}?{urllib.parse.urlencode(params)}',
            headers={'Authorization': f'cpanel {user}:{token}', 'Accept': 'application/json',
                     'User-Agent': 'Mozilla/5.0 MTT-Deploy-ReadOnly'})
        try:
            with urllib.request.urlopen(request, timeout=60) as response:
                answer = json.load(response)
            if answer.get('status') != 1:
                errors = ' '.join(str(e) for e in answer.get('errors') or [])
                print(f'{function} was refused: ' + clean(errors))
                return None
            return answer.get('data')
        except (OSError, ValueError) as error:
            print(f'{function} did not answer ({type(error).__name__}).')
            return None

    report(call, f'/home/{user}', os.environ['EXPECTED_SHA'])


if __name__ == '__main__':
    sys.exit(main())
