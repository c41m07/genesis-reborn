import { test, expect } from './support/isolated-test.mjs';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

for (const service of ['worker', 'simulation-worker']) {
  test(`Alertes : arrêt réel du ${service} isolé, signal récent et simulation sans mail`, async () => {
    const project=process.env.BROWSER_ROUTER;
    if(!/^genesis-browser-test-[0-9]+-[0-9]+$/.test(project)) throw new Error('Projet de test isolé requis.');
    const compose=['compose','-p',project,'--env-file','.env.local','-f','compose.yaml','-f','compose.browser-test.yaml'];
    if (process.env.BROWSER_PERSISTENCE === '1') compose.push('-f', 'compose.browser-persistence.yaml');
    const persistentMounts = () => ['database', 'rabbitmq'].map(service => {
      const id = execFileSync('docker', [...compose, 'ps', '-q', service], { encoding: 'utf8' }).trim();
      const mounts = JSON.parse(execFileSync('docker', ['inspect', '--format', '{{json .Mounts}}', id], { encoding: 'utf8' }));
      const destination = service === 'database' ? '/var/lib/mysql' : '/var/lib/rabbitmq';
      const mount = mounts.find(value => value.Destination === destination);
      return { service, type: mount?.Type, name: mount?.Name };
    });
    const mountsBefore = process.env.BROWSER_PERSISTENCE === '1' ? persistentMounts() : null;
    if (mountsBefore) expect(mountsBefore.map(mount => mount.type)).toEqual(['volume', 'volume']);
    const check=()=>{
      const result=spawnSync('bash',['scripts/operations-check.sh','--send'],{encoding:'utf8',env:{...process.env,COMPOSE_PROJECT_NAME:project,OPS_ENV_FILE:'.env.local',OPS_COMPOSE_FILE:'compose.yaml',OPS_ALERT_ENABLED:'0'}});
      if(![0,1].includes(result.status)) throw new Error(result.stderr+result.stdout);
      return JSON.parse(result.stdout);
    };
    // Le Compose de test isole les tmpfs : recopier les dates réelles observées dans les conteneurs.
    const signals = ['worker', 'simulation-worker', 'relay', 'notifier'];
    const collectSignal = name => {
      const file = 'var/run/' + name + '.heartbeat';
      const modified = execFileSync('docker', [...compose, 'exec', '-T', name, 'stat', '-c', '%Y', file], { encoding: 'utf8' }).trim();
      execFileSync('docker', [...compose, 'exec', '-T', 'app', 'touch', '-d', '@' + modified, file]);
    };
    execFileSync('docker', [...compose, 'exec', '-T', 'app', 'mkdir', '-p', 'var/run']);
    signals.forEach(collectSignal);
    const first=check();
    expect(first.delivery).toEqual({mode:'simulation',sent:0});
    expect(first.conditions[service].status).toBe('ok');
    try {
      execFileSync('docker',[...compose,'stop','--timeout','3',service],{stdio:'pipe'});
      const stopped=check();
      expect(stopped.conditions[service].status).toBe('alert');
      expect(stopped.conditions[service].grace).toBe(0);
      expect(stopped.conditions[service].message).toContain('supervision : exited');
      const otherWorker = service === 'worker' ? 'simulation-worker' : 'worker';
      expect(stopped.conditions[otherWorker].status).toBe('ok');
      expect(stopped.delivery).toEqual({mode:'simulation',sent:0});
    } finally { execFileSync('docker',[...compose,'up','-d','--wait',service],{stdio:'pipe'}); }
    if (mountsBefore) expect(persistentMounts()).toEqual(mountsBefore);
    collectSignal(service);
    await expect.poll(()=>check().conditions[service].status).toBe('ok');
  });
}


test('Sauvegarde : échec relayé au contrôle des alertes sans mail réel', async () => {
  const project=process.env.BROWSER_ROUTER;
  if(!/^genesis-browser-test-[0-9]+-[0-9]+$/.test(project)) throw new Error('Projet isolé requis.');
  const directory=mkdtempSync(join(tmpdir(),'genesis-backup-alert-test-'));
  try {
    execFileSync('python3',['scripts/backup-tools.py','record','--directory',directory,'--project',project,'--status','failed']);
    const result=spawnSync('bash',['scripts/operations-check.sh','--send'],{encoding:'utf8',env:{...process.env,COMPOSE_PROJECT_NAME:project,OPS_ENV_FILE:'.env.local',OPS_COMPOSE_FILE:'compose.yaml',GENESIS_PROJECT:project,BACKUP_DIR:directory}});
    expect(result.status).toBe(1);
    const snapshot=JSON.parse(result.stdout);
    expect(snapshot.delivery).toEqual({mode:'simulation',sent:0});
    expect(snapshot.conditions.backup.status).toBe('alert');
  } finally { rmSync(directory,{recursive:true,force:true}); }
});
