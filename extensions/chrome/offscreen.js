'use strict';
chrome.runtime.onMessage.addListener((message, sender, reply) => {
  if (sender.id !== chrome.runtime.id || message?.target !== 'offscreen' || message.type !== 'COPY') return false;
  const field = document.getElementById('clipboard');
  let copied = false;
  try {
    if (typeof message.text !== 'string' || message.text.length > 8192) throw new Error('Invalid clipboard text.');
    const url = new URL(message.text);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('Invalid short URL.');
    field.value = message.text;
    field.select();
    // Offscreen documents cannot receive focus. This compatibility method is
    // still needed when direct worker clipboard writes are not available.
    copied = document.execCommand('copy');
  } catch { copied = false; }
  finally { field.value = ''; }
  reply({ok: copied});
  return false;
});
