// Admin → Photos & videos → Add several photos: each photo is made smaller in the browser (phone photos are often
// larger than the server takes) and sent one at a time, so a slow line or one bad photo does not lose the others.
(() => {
  const form = document.getElementById('bulk-photos');
  if (!form || !window.fetch || !window.createImageBitmap) return;
  form.hidden = false;
  const input = form.querySelector('input[type=file]');
  const button = form.querySelector('button[type=submit]');
  const status = form.querySelector('[role=status]');
  const list = form.querySelector('ul');
  const MAX = 1600;

  const shrink = async (file) => {
    const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const k = Math.min(1, MAX / Math.max(bmp.width, bmp.height));
    const c = document.createElement('canvas');
    c.width = Math.round(bmp.width * k);
    c.height = Math.round(bmp.height * k);
    const ctx = c.getContext('2d');
    ctx.fillStyle = '#fff'; // a see-through PNG gets a white background, not black
    ctx.fillRect(0, 0, c.width, c.height);
    ctx.drawImage(bmp, 0, 0, c.width, c.height);
    bmp.close();
    const blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.86));
    if (!blob) throw new Error('This browser could not read the photo.');
    return blob;
  };

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    ev.stopImmediatePropagation(); // not the "Please wait" of a normal form
    const files = [...input.files];
    if (!files.length || button.disabled) return;
    button.disabled = true;
    list.textContent = '';
    let saved = 0;
    const title = form.elements.title.value.trim();
    for (const [i, file] of files.entries()) {
      status.textContent = `Sending photo ${i + 1} of ${files.length}…`;
      let error = '';
      try {
        const data = new FormData();
        data.set('csrf', form.elements.csrf.value);
        data.set('action', 'bulk');
        data.set('title', files.length > 1 ? `${title} ${i + 1}` : title);
        if (form.elements.on_home.checked) data.set('on_home', '1');
        data.set('photo', await shrink(file), 'photo.jpg');
        const r = await fetch('media.php', { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        const answer = await r.json();
        if (!answer.ok) error = answer.error || 'Not saved.';
      } catch (e) {
        error = e instanceof SyntaxError || e instanceof TypeError ? 'Not sent. Check the connection, or sign in again.' : 'This file could not be read as a photo.';
      }
      if (error) {
        const li = document.createElement('li');
        li.textContent = `${file.name}: ${error}`;
        list.append(li);
      } else saved++;
    }
    status.textContent = `${saved} of ${files.length} photos added.`;
    button.disabled = false;
    if (saved === files.length) location.href = 'media.php';
  }, true);
})();
