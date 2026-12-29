// Admin → Loyalty card: draws the patient's card number and name on the two card pictures, at print size (508 dpi),
// and saves each side as a photo for the card printer. What the page shows is exactly what is printed.
(() => {
  const root = document.getElementById('loyalty-card');
  if (!root) return;
  const { no, name } = root.dataset;
  const FONT = '"Open Sans Card", "Noto Sans Sinhala", "Noto Sans Tamil", sans-serif';
  const status = root.querySelector('[role=status]');
  const buttons = [...document.querySelectorAll('[data-needs-card]')];

  // the largest size, from max down to min, at which the text fits the width
  const fit = (ctx, text, width, max, min) => {
    let size = max;
    for (; size > min; size -= 2) { ctx.font = `700 ${size}px ${FONT}`; if (ctx.measureText(text).width <= width) break; }
    ctx.font = `700 ${size}px ${FONT}`;
    return size;
  };
  const picture = (src) => new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = no; i.src = src; });

  const draw = async () => {
    await Promise.all([document.fonts.load('700 60px "Open Sans Card"', no + name), document.fonts.load('700 60px "Noto Sans Sinhala"', name)]).catch(() => {});
    for (const canvas of root.querySelectorAll('canvas')) {
      const ctx = canvas.getContext('2d');
      ctx.drawImage(await picture(canvas.dataset.src), 0, 0, 1712, 1080);
      ctx.fillStyle = '#04205c';
      if (canvas.dataset.side === 'front') {
        fit(ctx, no, 350, 64, 30);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(no, 659, 682);
      } else {
        // one line, or two smaller ones for a long name; both stand on the printed line
        ctx.textAlign = 'left';
        ctx.textBaseline = 'alphabetic';
        const words = name.split(/\s+/);
        fit(ctx, name, 864, 62, 44);
        if (ctx.measureText(name).width <= 864 || words.length < 2) {
          fit(ctx, name, 864, 62, 20);
          ctx.fillText(name, 148, 690);
        } else {
          let cut = 1, best = Infinity;
          for (let i = 1; i < words.length; i++) {
            const w = Math.max(ctx.measureText(words.slice(0, i).join(' ')).width, ctx.measureText(words.slice(i).join(' ')).width);
            if (w < best) { best = w; cut = i; }
          }
          const lines = [words.slice(0, cut).join(' '), words.slice(cut).join(' ')];
          fit(ctx, ctx.measureText(lines[0]).width > ctx.measureText(lines[1]).width ? lines[0] : lines[1], 864, 46, 20);
          ctx.fillText(lines[0], 148, 634);
          ctx.fillText(lines[1], 148, 692);
        }
      }
    }
    buttons.forEach((b) => { b.disabled = false; });
  };

  const save = async (canvas) => {
    const blob = await new Promise((ok) => canvas.toBlob(ok, 'image/jpeg', 0.96));
    const bytes = new Uint8Array(await blob.arrayBuffer());
    // write the real size (508 dots per inch = 85.6 mm wide) into the file, so no program scales it
    if (bytes[6] === 0x4a && bytes[7] === 0x46) bytes.set([1, 1, 0xfc, 1, 0xfc], 13);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([bytes], { type: 'image/jpeg' }));
    a.download = `${no.replace(/\s+/g, '')}-${canvas.dataset.side}.jpg`;
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    status.textContent = `Saved ${a.download}.`;
  };

  root.querySelectorAll('[data-save]').forEach((b) => b.addEventListener('click', () => save(root.querySelector(`canvas[data-side=${b.dataset.save}]`))));

  // One side is a page of exactly the card's size with nothing else on it; both sides are a test on plain paper
  const paper = document.createElement('style');
  const sheet = document.createElement('div');
  sheet.id = 'lc-print';
  document.head.append(paper);
  document.body.append(sheet);
  const print = async (sides) => {
    paper.textContent = sides.length === 1 ? '@page { size: 85.6mm 54mm; margin: 0; }' : '@page { margin: 12mm; }';
    sheet.replaceChildren(...sides.map((side) => {
      const img = new Image();
      img.alt = '';
      img.src = root.querySelector(`canvas[data-side=${side}]`).toDataURL('image/jpeg', 0.96);
      return img;
    }));
    await Promise.all([...sheet.children].map((img) => img.decode()));
    window.print();
  };
  document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => print(b.dataset.print.split(' '))));
  draw().catch(() => { status.textContent = 'The card pictures did not load. Check the connection and open this page again.'; });
})();
