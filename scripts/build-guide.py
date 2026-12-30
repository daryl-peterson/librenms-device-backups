"""Refresh the GitHub Pages guide from the user instructions in README.md."""
from pathlib import Path
import re
import subprocess

root = Path(__file__).resolve().parents[1]
readme = (root / "README.md").read_text(encoding="utf-8")
instructions = readme[readme.index("## Installing"):readme.index("## Testing")]
body = subprocess.run(
    ["pandoc", "--from=gfm", "--to=html5", "--wrap=none", "--no-highlight"],
    input=instructions, text=True, capture_output=True, check=True,
).stdout
body = body.replace("<table>", '<div class="table-scroll"><table>').replace("</table>", "</table></div>")
# Place full-size, linked screenshots at the end of their guide sections.

illustrations = [
    ('by-device', 'run-and-monitor-backups', 'Device list with enrollment, latest attempt and action buttons', 'Use the eye icon to open backup history for an enrolled device.'),
    ('integrity-queue', 'audit-log', 'Queued integrity check with the request recorded in the audit log', 'The clock shows a pending check. The audit entry identifies who requested it.'),
    ('weekly-report', 'weekly-configuration-reports', 'Weekly configuration report with summary counts and devices with changed configurations', 'Select a device to review its comparison. Unchanged devices are included in the totals.'),
    ('ssh-status', 'enroll-a-device-and-check-ssh', 'SSH status with connected and unenrolled devices and their available actions', 'Check the last SSH result, test a saved connection or configure a new device.'),
]
for name, section, alt, caption in illustrations:
    start = body.index(f'id="{section}"')
    end = body.index("<h", start)
    body = body[:end] + f'<p><img src="screenshots/{name}.png" alt="{alt}" /></p>\n<p><em>{caption}</em></p>\n' + body[end:]

body = re.sub(
    r'<p><img src="(screenshots/[^"]+)" alt="([^"]+)" /></p>\s*<p><em>(.*?)</em></p>',
    r'<figure><a href="\1"><img src="\1" alt="\2" loading="lazy"></a><figcaption>\3</figcaption></figure>',
    body,
)
guide = root / "guide.html"
page = guide.read_text(encoding="utf-8")
start = page.index("<!-- BEGIN README -->") + len("<!-- BEGIN README -->")
end = page.index("<!-- END README -->", start)
guide.write_text(page[:start] + "\n" + body + page[end:], encoding="utf-8")
