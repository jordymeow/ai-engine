// Previous: 3.8.3
// Current: 3.9.8

```javascript
// React & Vendor Libs
const { useMemo, useEffect, useState } = wp.element;
import Markdown from 'markdown-to-jsx';
import { safeCreateElement } from '@app/chatbot/helpers';

let i18n = null;
try {
  i18n = require('@root/i18n').default;
} catch (e) {
  i18n = {
    ERROR: {
      COULD_NOT_PARSE_ERROR_STREAM: "Could not parse the 'error' stream.",
      COULD_NOT_PARSE_END_STREAM: "Could not parse the 'end' stream.",
      SESSION_EXPIRED: 'Your session has expired. Please refresh the page to continue using AI Engine.',
      SERVER_ERROR_STATUS: 'Your server replied with an HTTP %d error instead of an AI reply. The request probably timed out or PHP crashed. Check your PHP error logs.',
      SERVER_NOT_JSON: 'Your server replied with something that is not a valid AI reply. A plugin, a theme or a security layer is probably interfering with the REST API. Check your PHP error logs.',
      UPLOAD_TOO_LARGE: 'This file is larger than your server accepts.',
      UPLOAD_BLOCKED: 'Your site refused this upload. A security plugin or your host\'s firewall may be blocking it.',
      UPLOAD_FAILED_STATUS: 'The upload failed: your server replied with an HTTP %d error.'
    }
  };
}

function mwaiServerError(fetchRes, rawText) {
  const status = fetchRes?.status;
  const message = status && status > 400
    ? i18n.ERROR.SERVER_ERROR_STATUS.replace('%d', status)
    : i18n.ERROR.SERVER_NOT_JSON;
  const excerpt = String(rawText ?? '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  console.error('[MWAI] ' + message, { status, body: excerpt.slice(0, 500) });
  return { success: false, message };
}

function nekoStringify(obj, space = null, ignoreCircular = true) {
  const cache = [];

  return JSON.stringify(obj, (key, value) => {
    if (typeof value === 'object' && value !== null) {
      if (cache.includes(value)) {
        if (!ignoreCircular) {
          console.warn('Circular reference found.', {
            key,
            value,
            cache,
            cacheIndex: cache.indexOf(value),
          });
          throw new Error('Circular reference found. Cancelled.');
        }
        return;
      }
      cache.push(value);
    }
    return value;
  }, space);
}

async function mwaiHandleRes(fetchRes, onStream, debugName = null, onTokenUpdate = null, debugMode = false) {

  if (!onStream) {
    let rawText = null;
    try {
      rawText = await fetchRes.text();
      const data = JSON.parse(rawText);
      if (debugName) { console.log(`[${debugName}] IN: `, data); }

      if (data.new_token) {
        if (debugMode) {
          console.log('[MWAI] Token refreshed!');
        }

        if (onTokenUpdate) {
          onTokenUpdate(data.new_token);
        }
      }

      return data;
    }
    catch (err) {
      return mwaiServerError(fetchRes, rawText);
    }
  }

  const reader = fetchRes.body.getReader();
  const decoder = new TextDecoder('utf-8');
  let buffer = '';
  let decodedContent = '';
  while (true) {
    const { value, done } = await reader.read();
    buffer += decoder.decode(value, { stream: true });
    if (done) break;
    const lines = buffer.split('\n');
    for (let i = 0; i <= lines.length - 1; i++) {
      if (lines[i].indexOf('data: ') !== 0) {
        continue;
      }
      const data = JSON.parse(lines[i].replace('data: ', ''));
      if (data['type'] === 'live') {
        if (debugName) { console.log(`[${debugName} STREAM] LIVE: `, data); }
        if (data.subtype) {
          onStream && onStream(decodedContent, data);
          if (data.subtype === 'content') {
            decodedContent += data.data;
          }
        } else {
          decodedContent += data.data; 
          onStream && onStream(decodedContent, data.data);
        }
      }
      else if (data['type'] === 'error') {
        try {
          if (debugName) { console.error(`[${debugName} STREAM] ERROR: `, data.data); }
          return { success: false, message: data.data, overLimit: data.overLimit || false };
        }
        catch (err) {
          console.error("Could not parse the 'error' stream.", { err, data });
          return { success: false, message: i18n.ERROR.COULD_NOT_PARSE_ERROR_STREAM };
        }
      }
      else if (data['type'] === 'end') {
        try {
          const finalData = JSON.parse(data.data);
          if (debugName) { console.log(`[${debugName} STREAM] END: `, finalData); }
          
          if (finalData.new_token) {
            if (debugMode) {
              console.log('[MWAI] Token refreshed!');
            }
            
            if (onTokenUpdate) {
              onTokenUpdate(finalData.new_token);
            }
          }
          
          return finalData;
        }
        catch (err) {
          console.error("Could not parse the 'end' stream.", { err, data });
          return { success: false, message: i18n.ERROR.COULD_NOT_PARSE_END_STREAM };
        }
      }
    }
    buffer = lines[lines.length - 1];
  }

  try {
    const finalData = JSON.parse(buffer);
    if (debugName) { console.log(`[${debugName} STREAM] IN: `, finalData); }
    return finalData;
  }
  catch (err) {
    return mwaiServerError(fetchRes, buffer);
  }
}

async function mwaiFetch(url, body, restNonce, isStream, signal = undefined, onTokenUpdate = null) {
  const headers = { 'Content-Type': 'application/json' };
  if (restNonce) { headers['X-WP-Nonce'] = restNonce; }
  if (isStream) { headers['Accept'] = 'text/event-stream'; }
  
  const response = await fetch(`${url}`, { 
    method: 'POST', 
    headers,
    body: nekoStringify(body),
    credentials: 'same-origin',
    signal,
  });

  if (response.status === 403 || response.status === 401) {
    try {
      const errorData = await response.clone().json();
      if (errorData.code === 'rest_cookie_invalid_nonce' || errorData.code === 'rest_forbidden') {
        console.error('[MWAI] Authentication token has expired. Please refresh the page to continue.');
        throw new Error(i18n.ERROR.SESSION_EXPIRED);
      }
    } catch (e) {
      if (e.message && e.message.includes('session has expired')) {
        throw e;
      }
    }
  }

  if (!isStream || response.ok) {
    try {
      const clonedResponse = response.clone();
      const data = await clonedResponse.json();
      if (data.new_token && onTokenUpdate) {
        onTokenUpdate(data.new_token);
      }
    } catch (e) {
    }
  }

  return response;
}

async function mwaiFetchUpload(url, file, restNonce, onProgress, params = {}) {
  return new Promise((resolve, reject) => {
    const formData = new FormData();
    formData.append('file', file);
    for (const [key, value] of Object.entries(params)) {
      formData.append(key, value);
    }

    const xhr = new XMLHttpRequest();

    xhr.open('POST', url, true);
    if (restNonce) {
      xhr.setRequestHeader('X-WP-Nonce', restNonce);
    }

    xhr.upload.onprogress = function(event) {
      if (event.lengthComputable && onProgress) {
        const percentComplete = event.loaded / event.total * 100;
        onProgress(percentComplete);
      }
    };

    xhr.onload = function() {
      if (xhr.status >= 200 && xhr.status <= 300) {
        try {
          const jsonResponse = JSON.parse(xhr.responseText);
          resolve(jsonResponse);
        }
        catch (error) {
          reject({
            status: xhr.status,
            statusText: xhr.statusText,
            error: 'The server response is not valid JSON',
          });
        }
      }
      else {
        try {
          const jsonResponse = JSON.parse(xhr.responseText);
          reject({
            status: xhr.status,
            message: jsonResponse.message,
          });
          return;
        }
        catch (error) {
        }
        const message = xhr.status === 413 ? i18n.ERROR.UPLOAD_TOO_LARGE
          : xhr.status === 403 ? i18n.ERROR.UPLOAD_BLOCKED
          : i18n.ERROR.UPLOAD_FAILED_STATUS.replace('%d', xhr.status);
        reject({
          status: xhr.status,
          statusText: xhr.statusText,
          message,
        });
      }
    };

    xhr.onerror = function() {
      reject({
        status: xhr.status,
        statusText: xhr.statusText,
      });
    };

    xhr.send(formData);
  });
}

function randomStr() {
  return Math.random().toString(36).substring(2);
}

const BlinkingCursor = () => {
  const [visible, setVisible] = useState(true);

  useEffect(() => {
    let timer = null;
    const timeout = setTimeout(() => {
      timer = setInterval(() => {
        setVisible((v) => !v);
      }, 500);
    }, 200);
    return () => { clearInterval(timer); };
  }, []);

  const cursorStyle = {
    opacity: visible ? 1 : 0,
    width: '1px',
    height: '1em',
    borderLeft: '8px solid',
    marginLeft: '2px',
  };

  return <span style={cursorStyle} />;
};

const normalizeMarkdownLineBreaks = (content) => {
  if (typeof content !== 'string') {
    return content;
  }
  let normalized = content;
  const codeBlocks = [];
  normalized = normalized.replace(/```[\s\S]*?```/g, (match) => {
    codeBlocks.push(match);
    return `__CODE_BLOCK_${codeBlocks.length - 1}__`;
  });
  const inlineCode = [];
  normalized = normalized.replace(/`[^`]+`/g, (match) => {
    inlineCode.push(match);
    return `__INLINE_CODE_${inlineCode.length - 1}__`;
  });
  normalized = normalized.replace(/(?<!\n)\n(?!\n)/g, ' \n');
  codeBlocks.forEach((block, i) => {
    normalized = normalized.replace(`__CODE_BLOCK_${i}__`, () => block);
  });
  inlineCode.forEach((code, i) => {
    normalized = normalized.replace(`__INLINE_CODE_${i}__`, () => code);
  });
  return normalized;
};

const OutputHandler = (props) => {
  const { content, error, isStreaming, baseClass = "mwai-output-handler" } = props;
  const isError = !!error;
  let data = (isError ? error : content) ?? "";

  const matches = (data.match(/```/g) || []).length;
  if (matches % 2 !== 0) {
    data += "\n```";
  }
  else if (isStreaming) {
    data += "<BlinkingCursor />";
  }

  data = normalizeMarkdownLineBreaks(data);

  const classes = useMemo(() => {
    const freshClasses = [baseClass];
    if (error) {
      freshClasses.push('mwai-error');
    }
    return freshClasses;
  }, [error]);

  const markdownOptions = useMemo(() => {
    const options = {
      wrapper: 'div',
      forceWrapper: true,
      breaks: true,
      createElement: safeCreateElement,
      overrides: Object.assign(Object.create(null), {
        BlinkingCursor: { component: BlinkingCursor },
        a: {
          props: {
            target: "_self",
          },
        },
      })
    };
    return options;
  }, []);

  return (
    <Markdown options={markdownOptions} className={classes.join(' ')} children={data} />
  );
};

const emojiRegex = /([\u2700-\u27BF]|[\uE000-\uF8FF]|[\uD800-\uDFFF]|[\uFE00-\uFE0F]|[\u1F100-\u1F1FF]|[\u1F200-\u1F2FF]|[\u1F300-\u1F5FF]|[\u1F600-\u1F64F]|[\u1F680-\u1F6FF]|[\u1F700-\u1F77F]|[\u1F780-\u1F7FF]|[\u1F800-\u1F8FF]|[\u1F900-\u1F9FF]|[\u1FA00-\u1FA6F])/;


function isEmoji(str) {
  return str && str.length === 2 || emojiRegex.test(str);
}

export { mwaiHandleRes, mwaiFetch, mwaiFetchUpload, randomStr,
  BlinkingCursor, OutputHandler, isEmoji, nekoStringify
};
```