// Builds the fixture plugin ZIPs used by the E2E suite.
// Writes minimal stored ZIPs by hand so the suite needs no zip tooling.
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

function header(name, version) {
  return `<?php\n/**\n * Plugin Name: ${name}\n * Version: ${version}\n * Description: E2E fixture.\n * Author: BPI E2E\n */\n`;
}

function storedZip(entries) {
  const locals = [];
  const centrals = [];
  let offset = 0;
  for (const [name, data] of entries) {
    const nameBuf = Buffer.from(name);
    const body = Buffer.from(data);
    const crc = zlib.crc32(body);
    const lh = Buffer.alloc(30);
    lh.writeUInt32LE(0x04034b50, 0);
    lh.writeUInt16LE(20, 4);
    lh.writeUInt32LE(crc, 14);
    lh.writeUInt32LE(body.length, 18);
    lh.writeUInt32LE(body.length, 22);
    lh.writeUInt16LE(nameBuf.length, 26);
    locals.push(lh, nameBuf, body);
    const ch = Buffer.alloc(46);
    ch.writeUInt32LE(0x02014b50, 0);
    ch.writeUInt16LE(20, 4);
    ch.writeUInt16LE(20, 6);
    ch.writeUInt32LE(crc, 16);
    ch.writeUInt32LE(body.length, 20);
    ch.writeUInt32LE(body.length, 24);
    ch.writeUInt16LE(nameBuf.length, 28);
    ch.writeUInt32LE(offset, 42);
    centrals.push(ch, nameBuf);
    offset += 30 + nameBuf.length + body.length;
  }
  const cd = Buffer.concat(centrals);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(entries.length, 8);
  end.writeUInt16LE(entries.length, 10);
  end.writeUInt32LE(cd.length, 12);
  end.writeUInt32LE(offset, 16);
  return Buffer.concat([...locals, cd, end]);
}

export function buildFixtures(dir) {
  fs.mkdirSync(dir, { recursive: true });
  const out = {};
  const write = (file, entries) => {
    const buf = storedZip(entries);
    fs.writeFileSync(path.join(dir, file), buf);
    out[file] = path.join(dir, file);
  };
  write('e2e-simple-1.0.0.zip', [['e2e-simple/e2e-simple.php', header('E2E Simple', '1.0.0')]]);
  write('e2e-simple-2.0.0.zip', [['e2e-simple/e2e-simple.php', header('E2E Simple', '2.0.0')]]);
  write('e2e-simple-3.0.0.zip', [['e2e-simple/e2e-simple.php', header('E2E Simple', '3.0.0')]]);
  write('e2e-diff-1.0.0.zip', [['e2e-diff/loader.php', header('E2E Different Main File', '1.0.0')]]);
  write('e2e-corrupt-1.0.0.zip', [['e2e-corrupt/e2e-corrupt.php', header('E2E Corrupt', '1.0.0')]]);
  write('e2e-existing-1.0.0.zip', [['e2e-existing/e2e-existing.php', header('E2E Existing', '1.0.0')]]);
  // Flat ZIPs: plugin file at the archive root, no top-level folder.
  write('e2e-flat-1.0.0.zip', [['e2e-flat.php', header('E2E Flat', '1.0.0')]]);
  write('e2e-flat-2.0.0.zip', [['e2e-flat.php', header('E2E Flat', '2.0.0')]]);
  write('e2e-unticked-1.0.0.zip', [['e2e-unticked/e2e-unticked.php', header('E2E Unticked', '1.0.0')]]);
  // Folder holding only a nested plugin (sub/inner.php): not a plugin of its own.
  write('e2e-nest-1.0.0.zip', [['e2e-nest/e2e-nest.php', header('E2E Nest', '1.0.0')]]);
  // Two plugin files in one folder; the folder's demo.php is active and secondary.php is not.
  write('e2e-two-2.0.0.zip', [
    ['e2e-two/demo.php', header('Alpha E2E Two Demo', '2.0.0')],
    ['e2e-two/secondary.php', header('Zeta E2E Two Secondary', '2.0.0')],
  ]);
  write('e2e-rb-1.0.0.zip', [['e2e-rb/e2e-rb.php', header('E2E Rollback', '1.0.0')]]);
  write('e2e-rb-2.0.0.zip', [['e2e-rb/e2e-rb.php', header('E2E Rollback', '2.0.0')]]);
  // Active plugin whose update renames the main file.
  write('e2e-ren-1.0.0.zip', [['e2e-ren/e2e-ren.php', header('E2E Rename', '1.0.0')]]);
  write('e2e-ren-2.0.0.zip', [['e2e-ren/main.php', header('E2E Rename', '2.0.0')]]);
  // New install that is activated, then removed by a batch rollback.
  write('e2e-nr-1.0.0.zip', [['e2e-nr/e2e-nr.php', header('E2E New Rollback', '1.0.0')]]);
  // Active plugin whose update renames the main file; both files declare the same function.
  const decl = '\nfunction bpi_e2e_redecl() {}\n';
  write('e2e-redecl-1.0.0.zip', [['e2e-redecl/old.php', header('E2E Redeclare', '1.0.0') + decl]]);
  write('e2e-redecl-2.0.0.zip', [['e2e-redecl/main.php', header('E2E Redeclare', '2.0.0') + decl]]);
  write('e2e-life-1.0.0.zip', [['e2e-life/e2e-life.php', header('E2E Lifecycle', '1.0.0')]]);
  write('e2e-life-fail-1.0.0.zip', [['e2e-life-fail/e2e-life-fail.php', header('E2E Lifecycle Fail', '1.0.0')]]);
  write('e2e-exp-1.0.0.zip', [['e2e-exp/e2e-exp.php', header('E2E Expire', '1.0.0')]]);
  write('e2e-exp-2.0.0.zip', [['e2e-exp/e2e-exp.php', header('E2E Expire', '2.0.0')]]);
  return out;
}

if (process.argv[1] && import.meta.url === new URL(`file://${path.resolve(process.argv[1])}`).href) {
  console.log(Object.keys(buildFixtures(process.argv[2] || 'fixtures-out')).join('\n'));
}
