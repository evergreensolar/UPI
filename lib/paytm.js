// Asks Paytm for Business whether an order was paid.
// This is Paytm's unofficial merchant status endpoint: any error or odd answer means "not paid yet",
// and a payment counts only when the order ID, the exact amount and the currency all match.

export const DEFAULT_STATUS_URL = 'https://securegw.paytm.in/merchant-status/getTxnStatus';

export function toPaise(amount) {
  return Math.round(Number(amount) * 100);
}

export async function checkPaytm(order, { mid, statusUrl = DEFAULT_STATUS_URL, fetchImpl = fetch }) {
  const url = `${statusUrl}?JsonData=${encodeURIComponent(JSON.stringify({ MID: mid, ORDERID: order.id }))}`;

  let data;
  try {
    const res = await fetchImpl(url, {
      headers: { Accept: 'application/json' },
      signal: AbortSignal.timeout(10_000),
    });
    const text = await res.text();
    try {
      data = JSON.parse(text);
    } catch {
      // Paytm sends an HTML "Access Denied" page to some servers (often ones outside India).
      return { paid: false, reason: /access denied/i.test(text) ? 'paytm_blocked_server' : 'bad_response' };
    }
  } catch (err) {
    return { paid: false, reason: err.name === 'TimeoutError' ? 'timeout' : 'connection_failed' };
  }

  if (!data || typeof data !== 'object') return { paid: false, reason: 'bad_response' };
  if (data.STATUS !== 'TXN_SUCCESS') return { paid: false, reason: String(data.STATUS || 'pending').slice(0, 40) };
  if (data.ORDERID !== order.id) return { paid: false, reason: 'order_id_mismatch' };

  const amount = String(data.TXNAMOUNT ?? '');
  if (!/^\d+(\.\d{1,2})?$/.test(amount) || toPaise(amount) !== order.amount_paise) {
    return { paid: false, reason: 'amount_mismatch' };
  }
  if ((data.CURRENCY || 'INR') !== 'INR') return { paid: false, reason: 'currency_mismatch' };

  const utr = String(data.BANKTXNID || '').trim();
  const txnId = String(data.TXNID || '').trim();
  if (!utr && !txnId) return { paid: false, reason: 'missing_reference' };

  return {
    paid: true,
    utr: utr || null,
    txn_id: txnId || null,
    txn_date: data.TXNDATE || data.TXNDATETIME || null,
  };
}
