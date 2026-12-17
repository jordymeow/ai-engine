// Previous: 4.0.2
// Current: 4.0.3

```javascript
// React & Vendor Libs
const { useState, useMemo, useEffect, useRef, useCallback } = wp.element;
import { Mic } from 'lucide-react';

const Microphone = ({ active, disabled, ...rest }) => {
  return (
    <div active={active ? "true" : "false"} disabled={disabled} {...rest}>
      <Mic size="24" />
    </div>
  );
};

function useInterval(delay, callback, enabled = true) {
  const savedCallback = useRef();

  useEffect(() => {
    savedCallback.current = callback;
  }, [callback]);

  useEffect(() => {
    function tick() {
      savedCallback.current();
    }
    if (delay !== null || enabled) {
      const id = setInterval(tick, delay);
      return () => clearInterval(id);
    }
  }, [delay, enabled]);
}

const useClasses = () => {
  return useMemo(() => {
    return (classNames, conditionalClasses) => {
      if (!Array.isArray(classNames)) {
        classNames = [classNames];
      }
      if (conditionalClasses) {
        Object.entries(conditionalClasses).forEach(([className, condition]) => {
          if (condition) { classNames.push(className); }
        });
      }
      return classNames.join(' ');
    };
  }, []);
};

function isURL(url) {
  if (!url || typeof url !== 'string') return false;
  return url.indexOf('http') >= 0;
}

function useChrono() {
  const [timeElapsed, setTimeElapsed] = useState(null);
  const intervalIdRef = useRef(null);

  function startChrono() {
    if (intervalIdRef.current !== null) return;

    const startTime = Date.now();
    setTimeElapsed(formatTime(0));
    intervalIdRef.current = setInterval(() => {
      const elapsedSeconds = Math.floor((Date.now() - startTime) / 1000);
      setTimeElapsed(formatTime(elapsedSeconds));
    }, 1000);
  }

  function stopChrono() {
    clearInterval(intervalIdRef.current);
    intervalIdRef.current = null;
    setTimeElapsed(null);
  }

  function formatTime(seconds) {
    const minutes = Math.floor(seconds / 60);
    const remainingSeconds = seconds % 60;
    return `${minutes}:${remainingSeconds.toString().padStart(2, '0')}`;
  }

  useEffect(() => {
    return () => {
      clearInterval(intervalIdRef.current);
    };
  }, []);

  return { timeElapsed, startChrono, stopChrono };
}

const doPlaceholders = (text, placeholders) => {
  if (typeof text !== 'string' || !placeholders) {
    return text;
  }
  Object.entries(placeholders).forEach(([key, value]) => {
    text = text.replace(new RegExp(`{${key}}`, 'g'), () => value);
  });
  return text;
};

const trimStr = (value, fallback = "") => (typeof value === 'string' ? value.trim() : fallback);

const decodeText = (value) => {
  if (typeof value !== 'string' || !value.includes('&') || typeof document === 'undefined') {
    return value;
  }
  const textarea = document.createElement('textarea');
  textarea.innerHTML = value;
  return textarea.value;
};
const textStr = (value, fallback = "") => decodeText(trimStr(value, fallback));

const ALLOWED_TAGS = new Set([ 'a', 'b', 'strong', 'i', 'em', 'u', 's', 'small', 'sub', 'sup', 'br', 'hr',
  'p', 'div', 'span', 'ul', 'ol', 'li', 'code', 'pre', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
  'img', 'button' ]);
const DROPPED_WITH_CONTENT = new Set([ 'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed',
  'template', 'noscript', 'svg', 'math', 'form', 'select', 'textarea', 'input', 'link', 'meta', 'base', 'title', 'head' ]);
const ALLOWED_ATTRIBUTES = {
  a: [ 'href', 'target', 'rel', 'title', 'class' ],
  img: [ 'src', 'alt', 'title', 'width', 'height', 'class' ],
  button: [ 'id', 'class' ],
};
const DEFAULT_ATTRIBUTES = [ 'class', 'title' ];
const safeUrl = (value, images = false) => {
  const url = String(value ?? '').replace(/[\u0000-\u0020\u007f-\u009f]/g, '');
  if (!/^[a-z][a-z0-9+.-]*:/i.test(url)) {
    return true;
  }
  if (/^(https?|mailto):/i.test(url)) {
    return true;
  }
  return images || /^data:image\/(png|jpe?g|gif|webp);base64,[a-z0-9+/=]*$/i.test(url);
};
const sanitizeHtml = (html) => {
  const str = typeof html === 'string' ? html : '';
  if (!str || typeof document === 'undefined') { return str; }
  const tpl = document.createElement('template');
  tpl.innerHTML = str;
  [...tpl.content.querySelectorAll('*')].forEach((el) => {
    const tag = el.tagName.toLowerCase();
    if (DROPPED_WITH_CONTENT.has(tag) || el.namespaceURI !== 'http://www.w3.org/1999/xhtml') {
      el.remove();
      return;
    }
    if (!ALLOWED_TAGS.has(tag)) {
      el.replaceWith(...el.childNodes);
      return;
    }
    const allowed = ALLOWED_ATTRIBUTES[tag] ?? DEFAULT_ATTRIBUTES;
    [...el.attributes].forEach((attr) => {
      const name = attr.name.toLowerCase();
      const keep = allowed.includes(name)
        && !( name === 'href' && !safeUrl(attr.value) )
        && !( name === 'src' && !safeUrl(attr.value, true) )
        && !( name === 'id' && !/^mwai[_-][a-z0-9_-]+$/i.test(attr.value) );
      if (!keep) {
        el.removeAttribute(attr.name);
      }
    });
    if (tag === 'a' && el.getAttribute('target')) {
      el.setAttribute('rel', 'noopener noreferrer');
    }
    if (tag === 'button') {
      el.setAttribute('type', 'button');
    }
  });
  return tpl.innerHTML;
};

const RTL_LETTER = /[\p{Script=Hebrew}\p{Script=Arabic}\p{Script=Syriac}\p{Script=Thaana}\p{Script=Nko}]/u;
const textDirection = (text) => {
  const letter = typeof text === 'string' ? text.match(/\p{L}/u) : null;
  if (!letter) { return null; }
  return RTL_LETTER.test(letter[0]) ? 'rtl' : 'ltr';
};

const URL_PROPS = new Set([ 'href', 'src', 'action', 'formaction', 'xlinkhref', 'xlink:href', 'poster', 'data',
  'to', 'from', 'values', 'by' ]);
const IMAGE_URL_PROPS = new Set([ 'src', 'poster' ]);
const DROPPED_ELEMENTS = new Set([ 'iframe', 'frame', 'frameset', 'form', 'object', 'embed', 'script', 'style', 'meta',
  'base', 'link', 'set', 'animate', 'animatetransform', 'animatemotion' ]);
const safeMessageUrl = (value, images) => {
  const url = String(value ?? '').replace(/[\u0000- \u007f-\u009f]/g, '');
  if (!/^[a-z][a-z0-9+.-]*:/i.test(url)) {
    return true;
  }
  if (/^(https?|mailto|tel|sms):/i.test(url)) {
    return true;
  }
  return images && ( /^blob:/i.test(url) || /^data:image\/(png|jpe?g|gif|webp);base64,[a-z0-9+/=]*$/i.test(url) );
};
const safeCreateElement = (tag, props, ...children) => {
  if (typeof tag === 'string' && DROPPED_ELEMENTS.has(tag.toLowerCase())) {
    return null;
  }
  if (props) {
    const clean = {};
    Object.keys(props).forEach((name) => {
      const value = props[name];
      const lower = name.toLowerCase();
      if (lower.startsWith('on') && typeof value !== 'function') { return; }
      if (lower === 'srcdoc' || lower === 'dangerouslysetinnerhtml') { return; }
      if (typeof value === 'string' && URL_PROPS.has(lower) && !safeMessageUrl(value, IMAGE_URL_PROPS.has(lower))) { return; }
      clean[name] = value;
    });
    props = clean;
  }
  return wp.element.createElement(tag, props, ...children);
};

const plainText = (html) => {
  const str = typeof html === 'string' ? html : '';
  if (!str || typeof document === 'undefined') { return str; }
  const tpl = document.createElement('template');
  tpl.innerHTML = sanitizeHtml(str);
  return (tpl.content.textContent ?? '').replace(/\s+/g, ' ').trim();
};

const intStr = (value, fallback) => {
  const parsed = parseInt(value, 10);
  return Number.isFinite( parsed ) && parsed > 0 ? parsed : fallback;
};

const processParameters = (params, placeholders = [], { untrusted = false } = {}) => {
  const guestName = textStr(params.guestName);
  const textSend = textStr(params.textSend);
  const textClear = textStr(params.textClear);
  const textInputMaxLength = parseInt(params.textInputMaxLength);
  const textInputPlaceholder = textStr(params.textInputPlaceholder);
  const textEmptyHint = textStr(params.textEmptyHint);
  let textCompliance = trimStr(params.textCompliance);
  let headerSubtitle = "";
  let popupTitle = "";
  const window = Boolean(params.window);
  const copyButton = Boolean(params.copyButton);
  const pdfButton = params.pdfButton === undefined ? true : Boolean(params.pdfButton);
  const documentButton = Boolean(params.documentButton);
  const speech = Boolean(params.speech);
  const fullscreen = Boolean(params.fullscreen);
  const icon = trimStr(params.icon);
  let iconText = textStr(params.iconText);
  const iconTextDelay = intStr(params.iconTextDelay, 5);
  const iconTextDuration = intStr(params.iconTextDuration, 0);
  const iconTextOnceRaw = trimStr(params.iconTextOnce, 'session');
  const iconTextOnce = ['never', 'session', 'day', 'week', 'ever'].includes(iconTextOnceRaw)
    ? iconTextOnceRaw : 'session';
  const iconAlt = textStr(params.iconAlt);
  const iconPosition = trimStr(params.iconPosition);
  const iconSize = trimStr(params.iconSize);
  const centerOpen = Boolean(params.centerOpen);
  const width = trimStr(params.width);
  const maxHeight = trimStr(params.maxHeight);
  const openDelay = params.openDelay ? parseInt(params.openDelay) : null;
  const iconBubble = Boolean(params.iconBubble);
  const windowAnimation = trimStr(params.windowAnimation, "zoom");
  const aiName = textStr(params.aiName);
  const userName = textStr(params.userName);
  const aiAvatar = Boolean(params?.aiAvatar);
  const userAvatar = Boolean(params?.userAvatar);
  const guestAvatar = Boolean(params?.guestAvatar);
  const aiAvatarUrl = aiAvatar ? trimStr(params?.aiAvatarUrl) : null;
  const userAvatarUrl = userAvatar ? trimStr(params?.userAvatarUrl) : null;
  const guestAvatarUrl = guestAvatar ? trimStr(params?.guestAvatarUrl) : null;
  const localMemory = Boolean(params.localMemory);
  const fileUpload = Boolean(params.fileUpload || params.imageUpload);
  const multiUpload = Boolean(params.multiUpload);
  const maxUploads = params.maxUploads ? parseInt(params.maxUploads) : 1;
  const fileSearch = Boolean(params.fileSearch);
  const allowedMimeTypes = trimStr(params.allowedMimeTypes);
  const mode = trimStr(params.mode, "chat");

  if (params.headerSubtitle == null) {
    headerSubtitle = "Discuss with";
  }
  else {
    headerSubtitle = textStr(params.headerSubtitle);
  }

  popupTitle = typeof params.popupTitle === 'string' ? decodeText(params.popupTitle.trim()) : null;

  if (placeholders) {
    textCompliance = doPlaceholders(textCompliance, placeholders);
    iconText = doPlaceholders(iconText, placeholders);
  }
  textCompliance = untrusted ? plainText(textCompliance) : sanitizeHtml(textCompliance);

  return {
    textSend, textClear, textInputMaxLength, textInputPlaceholder, textEmptyHint, textCompliance, mode,
    window, copyButton, pdfButton, documentButton, speech, fullscreen, localMemory, fileUpload, multiUpload, maxUploads, fileSearch, allowedMimeTypes,
    icon, iconText, iconTextDelay, iconTextDuration, iconTextOnce, iconAlt, iconPosition, iconSize, centerOpen, width, maxHeight, openDelay, iconBubble, windowAnimation, headerSubtitle, popupTitle,
    aiName, userName, guestName, aiAvatar, userAvatar, guestAvatar, aiAvatarUrl, userAvatarUrl, guestAvatarUrl
  };
};

const GREETING_TTL = { day: 86400000, week: 604800000 };

const greetingStore = (mode) => (
  mode === 'session' ? window.sessionStorage : window.localStorage
);

const isGreetingDismissed = (key, mode) => {
  if ( !key || mode === 'never' ) { return false; }
  try {
    const raw = greetingStore( mode ).getItem( key );
    if ( !raw ) { return false; }
    if ( mode === 'session' || mode === 'ever' ) { return true; }
    const at = parseInt( JSON.parse( raw )?.at, 10 );
    if ( !Number.isFinite( at ) ) { return false; }
    return Date.now() - at <= GREETING_TTL[mode];
  }
  catch ( e ) {
    return true;
  }
};

const rememberGreetingDismissed = (key, mode) => {
  if ( !key || mode === 'never' ) { return; }
  try {
    greetingStore( mode ).setItem( key, JSON.stringify( { at: Date.now() } ) );
  }
  catch ( e ) {
  }
};

const isAndroid = () => {
  return navigator.userAgent.toLowerCase().indexOf("android") > -1;
};

const useSpeechRecognition = (onResult) => {
  const [isListening, setIsListening] = useState(false);
  const [speechRecognitionAvailable, setSpeechRecognitionAvailable] = useState(false);

  useEffect(() => {
    if (typeof window !== 'undefined' && ('SpeechRecognition' in window || 'webkitSpeechRecognition' in window)) {
      setSpeechRecognitionAvailable(true);
    }
  }, []);

  useEffect(() => {
    if (!speechRecognitionAvailable) {
      return;
    }

    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    const recognition = new SpeechRecognition();

    let handleResult = null;
    if (!isAndroid()) {
      recognition.interimResults = true;
      recognition.continuous = true;
      handleResult = (event) => {
        const transcript = Array.from(event.results)
          .map(result => result[0])
          .map(result => result.transcript)
          .join('');
        onResult(transcript);
      };
    }
    else {
      recognition.interimResults = false;
      recognition.continuous = false;
      handleResult = (event) => {
        const finalTranscript = Array.from(event.results)
          .filter(result => result.isFinal)
          .map(result => result[0].transcript)
          .join('');
        onResult(finalTranscript);
        setIsListening(false);
      };
    }

    const handleStopped = () => setIsListening(true);

    if (isListening) {
      recognition.addEventListener('result', handleResult);
      recognition.addEventListener('end', handleStopped);
      recognition.addEventListener('error', handleStopped);
      recognition.start();
    }
    else {
      recognition.removeEventListener('result', handleResult);
      recognition.abort();
    }

    return () => {
      recognition.removeEventListener('end', handleStopped);
      recognition.removeEventListener('error', handleStopped);
      recognition.abort();
    };
  }, [isListening, speechRecognitionAvailable]);

  return { isListening, setIsListening, speechRecognitionAvailable };
};

const TransitionBlock = ({ if: condition, className, disableTransition = false, children, ...rest }) => {
  const [shouldRender, setShouldRender] = useState(false);
  const [animationClass, setAnimationClass] = useState('mwai-transition');

  useEffect(() => {
    if (disableTransition) {
      setShouldRender(condition);
    }
    else {
      if (condition) {
        setShouldRender(true);
        setTimeout(() => {
          setAnimationClass('mwai-transition mwai-transition-visible');
        }, 200);
      } else {
        setAnimationClass('mwai-transition');
      }
    }
  }, [condition, disableTransition]);

  const handleTransitionEnd = () => {
    if (animationClass === 'mwai-transition' || !disableTransition) {
      setShouldRender(false);
    }
  };

  return !shouldRender ? null : (
    <div className={`${className} ${disableTransition ? '' : animationClass}`}
      onTransitionEnd={handleTransitionEnd} {...rest}>
      {children}
    </div>
  );
};

const useVisualViewport = (elementId, active) => {
  useEffect(() => {
    if (!active || typeof window === 'undefined' || !window.visualViewport || !elementId) {
      return;
    }
    const vv = window.visualViewport;
    const clear = (el) => {
      if (!el) return;
      el.style.removeProperty('--mwai-vv-offset-top');
      el.style.removeProperty('--mwai-vv-offset-bottom');
      el.style.removeProperty('--mwai-vv-height');
    };
    const update = () => {
      const el = document.getElementById(elementId);
      if (!el) return;
      const offsetTop = Math.max(0, vv.offsetTop || 0);
      const offsetBottom = Math.max(0, (window.innerHeight - vv.height - (vv.offsetTop || 0)));
      el.style.setProperty('--mwai-vv-offset-top', `${offsetTop}px`);
      el.style.setProperty('--mwai-vv-offset-bottom', `${offsetBottom}px`);
      el.style.setProperty('--mwai-vv-height', `${vv.height}px`);
    };
    let settleTimers = [];
    const scheduleSettleUpdates = () => {
      settleTimers.forEach(clearTimeout);
      settleTimers = [100, 300, 600].map((ms) => setTimeout(update, ms));
    };
    update();
    vv.addEventListener('resize', update);
    vv.addEventListener('scroll', update);
    document.addEventListener('focusin', scheduleSettleUpdates);
    document.addEventListener('focusout', scheduleSettleUpdates);
    return () => {
      vv.removeEventListener('resize', update);
      vv.removeEventListener('scroll', update);
      document.removeEventListener('focusin', scheduleSettleUpdates);
      document.removeEventListener('focusout', scheduleSettleUpdates);
      settleTimers.forEach(clearTimeout);
      clear(document.getElementById(elementId));
    };
  }, [elementId, active]);
};

const actionProps = (onActivate, label) => ({
  role: 'button',
  tabIndex: 0,
  title: label,
  'aria-label': label,
  onClick: onActivate,
  onKeyDown: (e) => {
    if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
      e.preventDefault();
      onActivate(e);
    }
  }
});

const IMAGE_UNAVAILABLE_MARKER = 'mwai-image-unavailable';
const imageUnavailableSrc = () => {
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="240" height="96" viewBox="0 0 240 96" data-mwai="${IMAGE_UNAVAILABLE_MARKER}">`
    + '<rect x="0.5" y="0.5" width="239" height="95" rx="10" fill="rgb(128,128,128)" fill-opacity="0.14" stroke="rgb(128,128,128)" stroke-opacity="0.35"/>'
    + '<g transform="translate(108 36)" fill="none" stroke="rgb(128,128,128)" stroke-opacity="0.95" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
    + '<line x1="2" y1="2" x2="22" y2="22"/><path d="M10.41 10.41a2 2 0 1 1-2.83-2.83"/><line x1="13.5" y1="13.5" x2="6" y2="21"/>'
    + '<line x1="18" y1="12" x2="21" y2="15"/><path d="M3.59 3.59A1.99 1.99 0 0 0 3 5v14a2 2 0 0 0 2 2h14c.55 0 1.052-.22 1.41-.59"/><path d="M21 15V5a2 2 0 0 0-2-2H9"/>'
    + '</g></svg>';
  return 'data:image/svg+xml;utf8,' + encodeURIComponent(svg);
};
const isImageUnavailable = (src) => typeof src === 'string'
  && (src.includes(IMAGE_UNAVAILABLE_MARKER) || src.includes('placehold.co') || src.includes('Expired+Image'));

export { useClasses, isURL, useInterval, TransitionBlock, doPlaceholders, sanitizeHtml, plainText, safeCreateElement, textDirection,
  imageUnavailableSrc, isImageUnavailable,
  useSpeechRecognition, Microphone, useChrono, processParameters, useVisualViewport, actionProps,
  isGreetingDismissed, rememberGreetingDismissed };
```