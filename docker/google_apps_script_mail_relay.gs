/**
 * Google Apps Script HTTPS Mail Relay cho UTH STATUS.
 * Deploy bằng tài khoản Google/Email sinh viên gửi OTP (hiennm1311@ut.edu.vn)
 * dạng Web App (Execute as: Me, Who has access: Anyone) và gắn URL vào UTH_MAIL_WEBHOOK_URL.
 */
const RELAY_SECRET = 'REPLACE_WITH_STRONG_RANDOM_SECRET';

function jsonResponse(payload) {
  return ContentService
    .createTextOutput(JSON.stringify(payload))
    .setMimeType(ContentService.MimeType.JSON);
}

function doPost(e) {
  try {
    const raw = (e && e.postData && e.postData.contents) ? e.postData.contents : '{}';
    const data = JSON.parse(raw);

    if (!RELAY_SECRET || data.secret !== RELAY_SECRET) {
      return jsonResponse({ ok: false, error: 'Unauthorized relay secret.' });
    }

    const toEmail = String(data.to_email || '').trim();
    const subject = String(data.subject || '').trim();
    const textBody = String(data.text || '');
    const htmlBody = String(data.html || '');

    if (!toEmail || !subject) {
      return jsonResponse({ ok: false, error: 'Missing required email fields.' });
    }

    const mailOpts = {
      to: toEmail,
      subject: subject,
      body: textBody || 'UTH STATUS OTP',
      htmlBody: htmlBody || undefined,
      name: 'UTH STATUS'
    };
    const replyTo = String(data.reply_to || '').trim();
    if (replyTo) {
      mailOpts.replyTo = replyTo;
    }
    MailApp.sendEmail(mailOpts);

    return jsonResponse({ ok: true });
  } catch (err) {
    return jsonResponse({ ok: false, error: String(err) });
  }
}
