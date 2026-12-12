// Small HTML pages. Everything that comes from data goes through esc().

export function esc(value) {
  return String(value ?? '').replace(/[&<>"']/g, (c) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
  ));
}

const style = `
  *{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f5f9;color:#14213d}
  .card{background:#fff;max-width:420px;margin:24px auto;padding:24px;border-radius:16px;box-shadow:0 2px 12px #0001;text-align:center}
  .wide{max-width:980px;text-align:left}
  h1{font-size:20px;margin:0 0 4px}.muted{color:#667085;font-size:14px}.amount{font-size:34px;font-weight:700;margin:12px 0}
  img.qr{width:260px;height:260px;margin:8px auto;display:block}
  .btn{display:inline-block;background:#0b5cff;color:#fff;border:0;border-radius:10px;padding:12px 18px;font-size:16px;text-decoration:none;cursor:pointer}
  .status{margin-top:14px;padding:10px;border-radius:10px;background:#fff7e0}
  .paid{background:#e3f8ea;color:#11663a}.expired{background:#fde8e8;color:#9b1c1c}
  table{width:100%;border-collapse:collapse;font-size:14px}td,th{padding:8px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
  input{padding:10px;border:1px solid #ccd;border-radius:8px;font-size:15px;width:100%}
  form.row{display:grid;grid-template-columns:1fr 2fr auto;gap:8px;margin:16px 0}
  .pill{padding:2px 8px;border-radius:20px;font-size:12px;background:#eee}.pill.paid{background:#e3f8ea}.pill.pending{background:#fff7e0}.pill.expired{background:#fde8e8}
  code{font-size:12px;word-break:break-all}
`;

function page(title, body, nonce) {
  return `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>${esc(title)}</title><style nonce="${nonce}">${style}</style></head><body>${body}</body></html>`;
}

export function payPage({ order, payeeName, qr, upiLink, nonce }) {
  const body = `
<div class="card">
  <h1>${esc(payeeName)}</h1>
  <div class="muted">${esc(order.note || 'Payment')}</div>
  <div class="amount">₹${esc(order.amount)}</div>
  <div id="pay-area">
    <img class="qr" src="${qr}" alt="UPI QR code">
    <div class="muted">Scan with any UPI app (GPay, PhonePe, Paytm, BHIM…)</div>
    <p><a class="btn" href="${esc(upiLink)}">Pay with UPI app</a></p>
    <div class="muted">Pay the exact amount. Don't change it in your UPI app.</div>
  </div>
  <div id="status" class="status">Waiting for payment… <span id="timer"></span></div>
  <div class="muted" style="margin-top:10px">Order ${esc(order.id)}</div>
</div>
<script nonce="${nonce}">
(function(){
  var id=${JSON.stringify(order.id)}, expires=new Date(${JSON.stringify(order.expires_at)}).getTime();
  var box=document.getElementById('status'), timer=document.getElementById('timer'), area=document.getElementById('pay-area');
  function tick(){var s=Math.max(0,Math.floor((expires-Date.now())/1000));timer.textContent=Math.floor(s/60)+':'+String(s%60).padStart(2,'0');}
  tick(); var t=setInterval(tick,1000);
  function poll(){
    fetch('/pay/'+encodeURIComponent(id)+'/status',{cache:'no-store'}).then(function(r){return r.json()}).then(function(d){
      if(d.status==='paid'){clearInterval(t);area.style.display='none';box.className='status paid';
        box.textContent='Payment received ✓'+(d.utr?' (UTR '+d.utr+')':'');
        if(d.redirect_url){setTimeout(function(){location.href=d.redirect_url},2500);} return;}
      if(d.status==='expired'){clearInterval(t);area.style.display='none';box.className='status expired';
        box.textContent='This payment request expired. If money was debited, contact the seller with your UTR.';return;}
      if(d.qr_expired){area.style.display='none';box.textContent='QR expired. Still checking for a payment you already made…';}
      setTimeout(poll,4000);
    }).catch(function(){setTimeout(poll,6000)});
  }
  setTimeout(poll,3000);
})();
</script>`;
  return page(`Pay ₹${order.amount} to ${payeeName}`, body, nonce);
}

export function adminPage({ orders, baseUrl, csrf, nonce, warning, created }) {
  const rows = orders.map((o) => `
    <tr>
      <td><code>${esc(o.id)}</code><br><span class="muted">${esc(new Date(o.created_at).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' }))}</span></td>
      <td>₹${esc(o.amount)}</td>
      <td>${esc(o.note)}${o.client_order_id ? `<br><span class="muted">ref ${esc(o.client_order_id)}</span>` : ''}</td>
      <td><span class="pill ${esc(o.status)}">${esc(o.status)}</span>${o.utr ? `<br><span class="muted">UTR ${esc(o.utr)}</span>` : ''}
        ${o.status === 'pending' && o.last_check_reason ? `<br><span class="muted">last check: ${esc(o.last_check_reason)}</span>` : ''}</td>
      <td><a href="${esc(`${baseUrl}/pay/${o.id}`)}" target="_blank" rel="noopener">Open link</a>
        ${o.status !== 'paid' ? `<form method="post" action="/admin/orders/${esc(o.id)}/check" style="display:inline">
          <input type="hidden" name="csrf" value="${esc(csrf)}"><button class="pill" style="cursor:pointer;border:0">Check now</button></form>` : ''}</td>
    </tr>`).join('');

  const body = `
<div class="card wide">
  <h1>UPI payments</h1>
  ${warning ? `<div class="status expired">${esc(warning)}</div>` : ''}
  ${created ? `<div class="status paid">Payment link created: <a href="${esc(`${baseUrl}/pay/${created}`)}" target="_blank" rel="noopener">${esc(`${baseUrl}/pay/${created}`)}</a></div>` : ''}
  <form class="row" method="post" action="/admin/orders">
    <input type="hidden" name="csrf" value="${esc(csrf)}">
    <input name="amount" placeholder="Amount (₹)" inputmode="decimal" required>
    <input name="note" placeholder="Note, e.g. Invoice 101" maxlength="50">
    <button class="btn">Create payment link</button>
  </form>
  <table><thead><tr><th>Order</th><th>Amount</th><th>Note</th><th>Status</th><th></th></tr></thead>
  <tbody>${rows || '<tr><td colspan="5" class="muted">No payments yet.</td></tr>'}</tbody></table>
</div>`;
  return page('UPI payments – admin', body, nonce);
}

export function messagePage(title, text, nonce) {
  return page(title, `<div class="card"><h1>${esc(title)}</h1><p class="muted">${esc(text)}</p></div>`, nonce);
}
