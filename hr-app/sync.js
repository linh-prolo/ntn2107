// Chép mã nguồn từ source/ sang app/ (dự án Expo).
// app.json được gộp thay vì chép đè, để giữ mã dự án Expo (projectId, owner) mà lệnh "eas init" đã ghi vào app/app.json.
const fs = require('fs');
const path = require('path');

const src = path.join(__dirname, 'source');
const dst = path.join(__dirname, 'app');

function copyDir(from, to) {
  fs.mkdirSync(to, { recursive: true });
  for (const entry of fs.readdirSync(from, { withFileTypes: true })) {
    const a = path.join(from, entry.name);
    const b = path.join(to, entry.name);
    if (entry.isDirectory()) {
      copyDir(a, b);
    } else if (!(from === src && entry.name === 'app.json')) {
      fs.copyFileSync(a, b);
    }
  }
}

function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (e) {
    return null;
  }
}

if (!fs.existsSync(path.join(dst, 'package.json'))) {
  console.error('Chua co du an trong thu muc app. Hay chay setup.bat truoc.');
  process.exit(1);
}

copyDir(src, dst);

const next = readJson(path.join(src, 'app.json'));
const current = readJson(path.join(dst, 'app.json'));
if (current && current.expo) {
  if (current.expo.owner) next.expo.owner = current.expo.owner;
  const projectId = current.expo.extra && current.expo.extra.eas && current.expo.extra.eas.projectId;
  if (projectId) {
    next.expo.extra = Object.assign({}, next.expo.extra, { eas: { projectId } });
  }
}
fs.writeFileSync(path.join(dst, 'app.json'), JSON.stringify(next, null, 2) + '\n');
console.log('Da dong bo ma nguon vao thu muc app.');
