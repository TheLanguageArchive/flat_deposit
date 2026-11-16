<?php
/** Standalone test of the actual remote-shell argument boundary. */
require_once dirname(__DIR__, 2) . '/flat_nextcloud/src/OccCommand.php';
use Drupal\flat_nextcloud\OccCommand;
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
foreach (['occ', 'php /var/www/html/occ', '/tmp/other.php', '/tmp/../occ', "/tmp/\n/occ", "/tmp/\0/occ"] as $path) {
  check(!OccCommand::isValidPath($path), 'Invalid path accepted');
  try { OccCommand::scan($path, 'user/files'); throw new LogicException('Invalid path was executable'); }
  catch (InvalidArgumentException $expected) {}
}
$directory = sys_get_temp_dir() . '/occ-command-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$stub = $directory . '/php';
file_put_contents($stub, '#!' . PHP_BINARY . "\n<?php echo json_encode(array_slice(\$argv, 1));\n");
chmod($stub, 0700);
try {
  foreach ([
    ['/var/www/html/occ', 'user/files/my folder'],
    ["/opt/Nextcloud's folder/occ", "user/files/a'; echo INJECTED; #"],
    ['/tmp/$(echo INJECTED)/occ', 'user/files/`echo INJECTED`'],
  ] as [$occ, $scan]) {
    $command = OccCommand::scan($occ, $scan);
    check(array_slice($command, 0, -1) === [
      '/usr/bin/ssh', '-i', '/etc/flat/ssh/id_nextcloud',
      '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
      '-o', 'UserKnownHostsFile=/etc/flat/ssh/known_hosts', '-o', 'GlobalKnownHostsFile=/dev/null',
      '-o', 'ConnectTimeout=10', 'www-data@nextcloud',
    ], 'Transport changed');
    // Run only the remote command against an argv-recording PHP stub, not SSH.
    $process = proc_open(['/bin/sh', '-c', end($command)], [
      0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $directory, ['PATH' => $directory]);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    check(proc_close($process) === 0, 'Remote command failed: ' . $error);
    check(json_decode($output, true) === ['-f', $occ, '--', 'files:scan', '--path=' . $scan], 'Arguments interpreted as shell syntax');
  }
  echo "PASS: fixed SSH transport, path validation, and remote shell argument isolation\n";
} finally {
  unlink($stub); rmdir($directory);
}
