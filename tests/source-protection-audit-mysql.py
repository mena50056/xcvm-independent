"""Exercise the actual audit CLI/SQL on a disposable private-socket MariaDB."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import pwd
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
BOOTSTRAP = r'''<?php
namespace XcVm\Core\Enum { enum BootContext { case Minimal; } }
namespace XcVm\Infrastructure\Database {
 final class AuditTestDatabase {
  private ?\PDO $pdo; private \PDOStatement $statement;
  public function __construct() {$this->pdo=new \PDO('mysql:unix_socket='.getenv('HORUS_AUDIT_TEST_SOCKET').';dbname=source_audit;charset=utf8mb4','root','',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);}
  public function query(string $sql,...$args):bool {$this->statement=$this->pdo->prepare($sql);return $this->statement->execute($args);}
  public function get_row():mixed {return $this->statement->fetch(\PDO::FETCH_ASSOC);}
  public function get_raw_rows():array {return $this->statement->fetchAll(\PDO::FETCH_ASSOC);}
  public function close_mysql():void {$this->pdo=null;}
 }
 final class DatabaseFactory {public static function open():AuditTestDatabase{return new AuditTestDatabase;}}
}
namespace {require __DIR__.'/vendor/autoload.php';class XC_Bootstrap {public static function boot(mixed $context):void{}}}
'''
SCHEMA = r'''
CREATE DATABASE source_audit;
USE source_audit;
CREATE TABLE servers(id INT PRIMARY KEY,is_main INT NOT NULL);
CREATE TABLE streams_types(type_id INT PRIMARY KEY,type_key VARCHAR(32));
CREATE TABLE streams(id INT PRIMARY KEY,type INT,stream_source TEXT,direct_source INT DEFAULT 0,direct_proxy INT DEFAULT 0,custom_ffmpeg TEXT,llod INT DEFAULT 0,tv_archive_server_id INT DEFAULT 0,vframes_server_id INT DEFAULT 0);
CREATE TABLE streams_servers(stream_id INT,server_id INT);
INSERT INTO servers VALUES(1,1),(2,0);
INSERT INTO streams_types VALUES(1,'live');
INSERT INTO streams VALUES
 (10,1,'["https://fixture.invalid/main.ts"]',0,0,'',0,0,0),
 (11,1,'["https://fixture.invalid/node.ts"]',0,0,'',0,0,0),
 (20,1,'["https://fixture.invalid/direct.ts"]',1,0,'',0,0,0),
 (21,1,'["https://fixture.invalid/proxy.ts"]',1,1,'',0,0,0);
INSERT INTO streams_servers VALUES(10,1),(11,2);
'''


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--receipt')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix='horus-source-audit-') as temporary:
        work = Path(temporary)
        data, socket = work / 'data', work / 'mysql.sock'
        user = pwd.getpwuid(os.geteuid()).pw_name
        with (work / 'mysql.private.log').open('wb') as log:
            installed = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(data), '--user='+user,
                '--auth-root-authentication-method=normal', '--skip-test-db', '--innodb-log-file-size=8M'],
                stdout=log, stderr=log, timeout=60)
            assert installed.returncode == 0, 'Disposable MariaDB initialization failed'
            process = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(data), '--socket='+str(socket),
                '--pid-file='+str(work/'mysql.pid'), '--skip-networking', '--user='+user,
                '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M', '--skip-log-bin'], stdout=log, stderr=log)
            try:
                client = ['mariadb', '--no-defaults', '--socket='+str(socket), '-uroot', '--batch', '--skip-column-names']
                ready = False
                for _ in range(100):
                    result = subprocess.run(client, input=b'SELECT 1;', capture_output=True, timeout=5)
                    if result.returncode == 0:
                        ready = True
                        break
                    time.sleep(0.1)
                assert ready, 'Disposable MariaDB did not become ready'

                def sql(statement):
                    answer = subprocess.run(client, input=statement.encode(), capture_output=True, timeout=15)
                    assert answer.returncode == 0, 'Synthetic SQL fixture failed'
                    return answer.stdout

                sql(SCHEMA)
                def business_fingerprint():
                    digest = hashlib.sha256()
                    for table, order in [('servers', 'id'), ('streams_types', 'type_id'), ('streams', 'id'), ('streams_servers', 'stream_id,server_id')]:
                        digest.update(table.encode('ascii') + b'\0')
                        digest.update(sql('SELECT * FROM source_audit.' + table + ' ORDER BY ' + order + ';'))
                    return digest.hexdigest()

                before = business_fingerprint()
                app = work / 'app'
                (app/'vendor').mkdir(parents=True)
                (app/'bootstrap.php').write_text(BOOTSTRAP, encoding='utf-8')
                (app/'vendor/autoload.php').write_text('<?php require getenv("HORUS_AUDIT_PROJECT")."/panel/src/vendor/autoload.php";\n', encoding='utf-8')
                env = dict(os.environ, HORUS_AUDIT_TEST_SOCKET=str(socket), HORUS_AUDIT_PROJECT=str(ROOT))

                def audit(server_id):
                    report = work / ('audit-'+str(server_id)+'.json')
                    answer = subprocess.run(['php', str(ROOT/'deployment/source_protection_audit.php'),
                        '--app-root='+str(app), '--server-id='+str(server_id), '--output='+str(report)],
                        capture_output=True, env=env, timeout=15)
                    assert b'fixture.invalid' not in answer.stdout+answer.stderr
                    assert answer.stdout.strip(), 'Audit CLI returned no report (exit '+str(answer.returncode)+')'
                    document = json.loads(answer.stdout)
                    assert report.stat().st_mode & 0o777 == 0o600
                    assert json.loads(report.read_text(encoding='utf-8')) == document
                    assert document['schema'] == 'horus-source-audit-v1' and document['server_id'] == server_id
                    assert isinstance(document['generated_at'], int) and abs(time.time()-document['generated_at']) < 30
                    return answer.returncode, document

                code, main_report = audit(1)
                assert code == 3 and not main_report['source_protection_ready']
                assert main_report['counts']['assigned'] == 3
                assert main_report['counts']['direct_redirect'] == main_report['counts']['direct_proxy'] == 1
                code, node_report = audit(2)
                assert code == 0 and node_report['source_protection_ready']
                assert node_report['counts']['assigned'] == 1
                sql("INSERT INTO source_audit.streams VALUES(30,1,'[\"rtsp://fixture.invalid/archive\"]',0,0,'',0,2,0);")
                code, archive_report = audit(2)
                assert code == 3 and archive_report['counts']['unsupported_schemes'] == 1
                sql('DELETE FROM source_audit.streams WHERE id=30;')
                assert business_fingerprint() == before
            finally:
                process.terminate()
                try:
                    process.wait(timeout=15)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)
        receipt = {'accepted': True, 'production_access': False, 'private_socket_only': True,
                   'MAIN_unassigned_direct_sources_blocked': True, 'LB_unassigned_MAIN_directs_not_misclassified': True,
                   'archive_assignments_audited': True, 'business_fixture_data_unchanged': True, 'audit_file_mode': '0600'}
        if args.receipt:
            Path(args.receipt).write_text(json.dumps(receipt, indent=2)+'\n', encoding='utf-8')
        print(json.dumps(receipt))


if __name__ == '__main__':
    main()
