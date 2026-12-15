// Previous: 3.9.9
// Current: 4.0.2

```javascript
// React & Vendor Libs
const { useState, useEffect, useCallback, useRef } = wp.element;

import { mwaiHandleRes, mwaiFetch, randomStr, nekoStringify } from '@app/helpers';
import { applyFilters } from '@app/chatbot/MwaiAPI';
import useRestNonce from '@app/components/chat/useRestNonce';
import useChatUploads from '@app/components/chat/useChatUploads';

import { __ } from '@app/chatbot/texts';
import { chatStorage } from '@app/chatbot/helpers/storageKey';

export default function useChatSession(options) {
  const {
    botId, customId, contextId, initialSessionId, restUrl, stream, atts,
    debugMode, eventLogs, localStorageKey, initialNonce,
    rawUserName = 'User: ', rawAiName = 'AI: ',
    multiUpload = false, maxUploads = 5,
    inputText, setInputText,
    chatbotInputRef, hasFocusRef,
    makeInitialMessages = () => [],
    onQueryStart = null,
    onCleared = null,
    onActions = null, onShortcuts = null, onBlocks = null,
    extraState = null,
  } = options;

  const [ sessionId, setSessionId ] = useState(initialSessionId);
  const { restNonce, restNonceRef, busyNonce, updateToken, refreshRestNonce } = useRestNonce({
    initialNonce, restUrl, onSessionId: setSessionId,
  });

  const [ messages, setMessages ] = useState([]);
  const messagesRef = useRef([]);
  useEffect(() => { messagesRef.current = messages; }, [messages]);
  const [ chatId, setChatId ] = useState(randomStr());
  const abortRef = useRef(null);
  const lastSentRef = useRef({ file: null, files: [] });
  const sentAttachmentsRef = useRef(new Map());
  const attachmentsOf = useCallback((messageId) => sentAttachmentsRef.current.get(messageId) || null, []);
  const [ locked, setLocked ] = useState(false);
  const [ error, setError ] = useState(null);
  const [ busy, setBusy ] = useState(false);
  const [ lastFailedQuery, setLastFailedQuery ] = useState(null);
  const [ serverReply, setServerReply ] = useState();
  const [ previousResponseId, setPreviousResponseId ] = useState(null);

  const saveMessages = useCallback((messages) => {
    if (!localStorageKey) {
      return;
    }
    if ((messages ?? []).some(msg => typeof msg?.id === 'string' && msg.id.startsWith('preview-'))) {
      return;
    }
    chatStorage.set(localStorageKey, nekoStringify({
      ...(typeof extraState === 'function' ? (extraState() || {}) : {}),
      chatId: chatId,
      messages: (messages ?? []).filter(msg => msg.role !== 'error' || !msg.isError)
    }));
  }, [localStorageKey, chatId, extraState]);

  const resetError = () => {
    setError(null);
  };

  const addErrorMessage = useCallback((errorText, failedQuery = null, isNotice = false) => {
    const errorMessage = {
      id: randomStr(),
      role: 'error',
      content: errorText,
      who: 'Error',
      timestamp: new Date().getTime(),
      isError: true,
      isNotice: isNotice,
      failedQuery: failedQuery
    };
    setMessages(prevMessages => [...prevMessages, errorMessage]);
    setLastFailedQuery(failedQuery);
  }, []);

  const { uploadedFile, setUploadedFile, uploadedFiles, setUploadedFiles, isUploading,
    onFileUpload, onUploadFile, resetUploadedFile,
    addUploadedFile, removeUploadedFile, resetUploadedFiles, onMultiFileUpload
  } = useChatUploads({
    restUrl, restNonceRef, refreshRestNonce,
    onError: addErrorMessage,
    onBeforeUpload: () => setMessages(prevMessages => prevMessages.filter(msg => !msg.isError)),
    multiUpload, maxUploads,
  });

  const resetMessages = () => {
    resetUploadedFile();
    setPreviousResponseId(null);
    setMessages(makeInitialMessages());
  };

  const UNDO_CLEAR_MS = 8000;
  const [ canUndoClear, setCanUndoClear ] = useState(false);
  const clearedRef = useRef(null);
  const undoTimerRef = useRef(null);
  const chatIdRef = useRef(chatId);
  chatIdRef.current = chatId;
  const previousResponseIdRef = useRef(previousResponseId);
  previousResponseIdRef.current = previousResponseId;

  const forgetCleared = useCallback(() => {
    clearTimeout(undoTimerRef.current);
    clearedRef.current = null;
    setCanUndoClear(false);
  }, []);

  const undoClear = useCallback(() => {
    const cleared = clearedRef.current;
    if (!cleared) {
      return;
    }
    forgetCleared();
    setChatId(cleared.chatId);
    setPreviousResponseId(cleared.previousResponseId);
    setMessages(cleared.messages);
    if (localStorageKey && cleared.stored) {
      chatStorage.set(localStorageKey, cleared.stored);
    }
  }, [forgetCleared, localStorageKey]);

  useEffect(() => {
    if (clearedRef.current && messages !== clearedRef.current.messages
      && messages.some(message => message.role === 'user')) {
      forgetCleared();
    }
  }, [messages, forgetCleared]);

  useEffect(() => () => clearTimeout(undoTimerRef.current), []);

  const onClear = useCallback(async ({ chatId = null } = {}) => {
    if (abortRef.current) {
      abortRef.current.abort();
      abortRef.current = null;
    }
    const current = messagesRef.current || [];
    if (current.some(message => message.role === 'user')) {
      clearedRef.current = {
        messages: current,
        chatId: chatIdRef.current,
        previousResponseId: previousResponseIdRef.current,
        stored: localStorageKey ? chatStorage.get(localStorageKey) : null,
      };
      setCanUndoClear(true);
      clearTimeout(undoTimerRef.current);
      undoTimerRef.current = setTimeout(forgetCleared, UNDO_CLEAR_MS);
    }
    if (!chatId) {
      chatId = randomStr();
    }
    await setChatId(chatId);
    if (localStorageKey) {
      chatStorage.remove(localStorageKey);
    }
    resetMessages();
    setInputText('');
    if (onCleared) {
      onCleared();
    }
    setPreviousResponseId(null);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [botId, localStorageKey, onCleared, forgetCleared]);

  useEffect(() => {
    if (!serverReply) {
      return;
    }
    setBusy(false);
    const freshMessages = [...messages];
    const lastMessage = freshMessages.length > 0 ? freshMessages[freshMessages.length - 1] : null;

    if (!serverReply.success) {
      if (lastMessage?.role === 'assistant' && lastMessage.isQuerying) {
        freshMessages.pop();
      }

      const userMessageIndex = freshMessages.length - 2;
      let textToRetry = null;
      let fileToRetry = null;
      if (userMessageIndex >= 0 && freshMessages[userMessageIndex].role === 'user') {
        const userMessage = freshMessages[userMessageIndex];
        const content = userMessage.content;
        const markdownMatch = content.match(/^(?:\!\[.*?\]\(.*?\)|\[.*?\]\(.*?\))\n(.*)$/s);
        textToRetry = markdownMatch ? markdownMatch[1] : content;
        fileToRetry = lastSentRef.current.file;
      }

      setMessages(freshMessages);
      saveMessages(freshMessages);

      addErrorMessage(serverReply.message, textToRetry
        ? { text: textToRetry, file: fileToRetry, files: lastSentRef.current.files } : null);
      return;
    }

    if (lastMessage?.role === 'assistant' && lastMessage.isQuerying) {
      lastMessage.content = applyFilters('ai.reply', serverReply.reply, { chatId, botId });
      if (serverReply.images) {
        lastMessage.images = serverReply.images;
      }
      lastMessage.timestamp = new Date().getTime();
      delete lastMessage.isQuerying;
      if (onActions) { onActions(serverReply?.actions, lastMessage); }
      if (onBlocks) { onBlocks(serverReply?.blocks); }
      if (onShortcuts) { onShortcuts(serverReply?.shortcuts); }
    }
    else if (lastMessage?.role === 'assistant' && lastMessage.isStreaming) {
      lastMessage.content = applyFilters('ai.reply', serverReply.reply, { chatId, botId });
      if (serverReply.images) {
        lastMessage.images = serverReply.images;
      }
      lastMessage.timestamp = new Date().getTime();
      delete lastMessage.isStreaming;
      if ((debugMode || eventLogs) && lastMessage.streamEvents) {
        const now = new Date().getTime();
        const startTime = lastMessage.streamEvents[0]?.timestamp || now;
        const duration = now - startTime;

        let durationText;
        if (duration <= 1000) {
          durationText = `${duration}ms`;
        } else if (duration < 60000) {
          durationText = `${(duration / 1000).toFixed(1)}s`;
        } else {
          const minutes = Math.floor(duration / 60000);
          const seconds = ((duration % 60000) / 1000).toFixed(0);
          durationText = `${minutes}m ${seconds}s`;
        }

        lastMessage.streamEvents.push({
          type: 'event',
          subtype: 'status',
          data: `Request completed in ${durationText}.`,
          timestamp: now
        });
      }
      if (onActions) { onActions(serverReply?.actions, lastMessage); }
      if (onBlocks) { onBlocks(serverReply?.blocks); }
      if (onShortcuts) { onShortcuts(serverReply?.shortcuts); }
    }
    else {
      const newMessage = {
        id: randomStr(),
        role: 'assistant',
        content: applyFilters('ai.reply', serverReply.reply, { botId, chatId, customId }),
        who: rawAiName,
        timestamp: new Date().getTime(),
      };
      if (serverReply.images) {
        newMessage.images = serverReply.images;
      }
      if (onActions) { onActions(serverReply?.actions, newMessage); }
      if (onBlocks) { onBlocks(serverReply?.blocks); }
      if (onShortcuts) { onShortcuts(serverReply?.shortcuts); }
      freshMessages.push(newMessage);
    }

    if (serverReply.speechToken) {
      const last = freshMessages[freshMessages.length - 1];
      if (last?.role === 'assistant') {
        last.speechToken = serverReply.speechToken;
        if (last.content !== serverReply.reply) {
          last.speechText = serverReply.reply;
        }
      }
    }

    if (serverReply.approval) {
      const last = freshMessages[freshMessages.length - 1];
      if (last && last.role === 'assistant') {
        last.approval = serverReply.approval;
      }
    }

    if (serverReply.responseId) {
      setPreviousResponseId(serverReply.responseId);
    }
    else if (serverReply.resetResponseId) {
      setPreviousResponseId(null);
    }

    setMessages(freshMessages);
    saveMessages(freshMessages);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [serverReply]);

  const onSubmit = useCallback(async (textQuery, options = {}) => {
    const { shortcutId = null, displayText = null, attachments = null } = options;

    if (locked) {
      console.warn('AI Engine: Chatbot is locked (e.g., GDPR consent required).');
      return;
    }

    if (busy) {
      console.error('AI Engine: There is already a query in progress.');
      return;
    }

    if (typeof textQuery !== 'string') {
      textQuery = inputText;
    }

    const currentFile = attachments ? attachments.file : uploadedFile;
    const currentFiles = attachments ? (attachments.files || []) : (multiUpload ? uploadedFiles : []);
    const hasUploadedFiles = multiUpload
      ? currentFiles.some(f => f.uploadedId)
      : !!currentFile?.uploadedId;

    const filteredQuery = applyFilters('user.query', textQuery, {
      chatId,
      botId,
      customId,
      files: currentFiles,
      messageCount: messages.length
    });

    const emptyButHasFiles = hasUploadedFiles && filteredQuery === textQuery;
    if (!filteredQuery && filteredQuery !== 0 && !shortcutId && !emptyButHasFiles) {
      return;
    }
    textQuery = filteredQuery;

    const currentImageUrl = currentFile?.uploadedUrl;
    const mimeType = currentFile?.localFile?.type;
    const isImage = mimeType ? mimeType.startsWith('image') : false;

    let textDisplay = displayText || textQuery;

    let userImages = [];
    let userFiles = [];

    if (multiUpload && currentFiles.length > 0) {
      const fileLinks = [];
      currentFiles.forEach(file => {
        const fileMimeType = file.localFile?.type;
        const fileIsImage = fileMimeType ? fileMimeType.startsWith('image') : false;
        if (fileIsImage) {
          userImages.push(file.uploadedUrl);
        } else {
          userFiles.push({ name: file.localFile?.name || 'Uploaded File', url: file.uploadedUrl });
          fileLinks.push(`[${file.localFile?.name || 'Uploaded File'}](${file.uploadedUrl} "mwai-upload")`);
        }
      });
      if (fileLinks.length > 0) {
        textDisplay = `${fileLinks.join(' ')}\n\n${textQuery}`;
      }
    } else if (currentImageUrl) {
      if (isImage) {
        userImages.push(currentImageUrl);
      } else {
        userFiles.push({ name: 'Uploaded File', url: currentImageUrl });
        textDisplay = `[Uploaded File](${currentImageUrl} "mwai-upload")\n\n${textQuery}`;
      }
    }

    setBusy(true);
    setInputText('');
    if (onQueryStart) {
      onQueryStart();
    }
    lastSentRef.current = {
      file: !multiUpload && currentFile?.uploadedId ? currentFile : null,
      files: multiUpload ? (currentFiles || []).filter(f => f.uploadedId) : [],
    };
    resetUploadedFile();
    if (multiUpload) {
      resetUploadedFiles();
    }

    const currentMessages = messagesRef.current;

    const userMessageId = randomStr();
    if (lastSentRef.current.file || lastSentRef.current.files.length) {
      sentAttachmentsRef.current.set(userMessageId, lastSentRef.current);
    }
    const bodyMessages = [...currentMessages, {
      id: userMessageId,
      role: 'user',
      content: textDisplay,
      who: rawUserName,
      timestamp: new Date().getTime(),
      ...(userImages.length > 0 && { userImages }),
      ...(displayText && { shortcutName: displayText }),
    }];
    saveMessages(bodyMessages);
    const freshMessageId = randomStr();
    const freshMessages = [...bodyMessages, {
      id: freshMessageId,
      role: 'assistant',
      content: stream ? '' : null,
      who: rawAiName,
      timestamp: null,
      isQuerying: stream ? false : true,
      isStreaming: stream ? true : false,
      streamEvents: stream && (debugMode || eventLogs) ? [] : undefined
    }];
    setMessages(freshMessages);

    const body = {
      botId: botId,
      customId: customId,
      session: sessionId,
      chatId: chatId,
      contextId: contextId,
      messages: currentMessages.filter(msg => msg.role !== 'error' && !msg.isError
        && !(typeof msg.id === 'string' && msg.id.startsWith('preview-'))),
      newMessage: shortcutId ? '' : textQuery,
      newFileId: multiUpload ? null : currentFile?.uploadedId,
      newFileIds: multiUpload ? currentFiles.map(f => f.uploadedId).filter(id => id) : null,
      stream,
      ...atts
    };

    if (shortcutId) {
      body.shortcutId = shortcutId;
      if (displayText) {
        body.shortcutName = displayText;
      }
    }

    if (previousResponseIdRef.current) {
      body.previousResponseId = previousResponseIdRef.current;
    }
    try {
      if (debugMode) {
        // eslint-disable-next-line no-console
        console.log('[CHATBOT] OUT: ', body);
      }
      const streamCallback = !stream ? null : (content, streamData) => {
        if (debugMode && streamData && streamData.subtype) {
          console.log('[CHATBOT] STREAM EVENT:', streamData);
        }
        setMessages(messages => {
          const freshMessages = [...messages];
          const lastMessage = freshMessages.length > 0 ? freshMessages[freshMessages.length - 1] : null;
          if (lastMessage && lastMessage.id === freshMessageId) {
            lastMessage.content = content;
            lastMessage.timestamp = new Date().getTime();
            if (streamData && streamData.subtype) {
              if (!lastMessage.streamEvents) {
                lastMessage.streamEvents = [];
              }
              lastMessage.streamEvents.push({
                ...streamData,
                timestamp: new Date().getTime()
              });
            }
          }
          return freshMessages;
        });
      };

      const nonce = restNonceRef.current ?? await refreshRestNonce();

      const abortController = new AbortController();
      abortRef.current = abortController;

      if (stream && (debugMode || eventLogs) && streamCallback) {
        streamCallback('', {
          type: 'event',
          subtype: 'status',
          data: 'Request sent...',
          timestamp: new Date().getTime()
        });
      }

      const res = await mwaiFetch(`${restUrl}/mwai-ui/v1/chats/submit`, body, nonce, stream, abortController.signal, updateToken);
      const data = await mwaiHandleRes(res, streamCallback, debugMode ? "CHATBOT" : null, updateToken, debugMode);
      abortRef.current = null;

      if (!data.success && data.message) {
        const updatedMessages = [ ...freshMessages ];
        updatedMessages.pop();

        const userMessageIndex = updatedMessages.length - 1;
        let textToRetry = null;
        let fileToRetry = null;
        if (userMessageIndex >= 0 && updatedMessages[userMessageIndex].role === 'user') {
          const userMessage = updatedMessages[userMessageIndex];
          const content = userMessage.content;
          const markdownMatch = content.match(/^(?:\!\[.*?\]\(.*?\)|\[.*?\]\(.*?\))\n(.*)$/s);
          textToRetry = markdownMatch ? markdownMatch[1] : content;
          fileToRetry = lastSentRef.current.file;
        }

        setMessages(updatedMessages);
        saveMessages(updatedMessages);

        if (data.overLimit) {
          addErrorMessage(data.message, null, true);
          setLocked(true);
        }
        else {
          addErrorMessage(data.message, textToRetry
            ? { text: textToRetry, file: fileToRetry, files: lastSentRef.current.files } : null);
        }

        setBusy(false);
        return;
      }


      setServerReply(data);
    }
    catch (err) {
      abortRef.current = null;

      if (err?.name === 'AbortError') {
        setBusy(false);
        setMessages(prevMessages => {
          const fresh = [...prevMessages];
          const last = fresh[fresh.length - 1];
          if (last && last.id === freshMessageId) {
            if (last.content) {
              fresh[fresh.length - 1] = { ...last, isQuerying: false, isStreaming: false,
                stopped: true, timestamp: new Date().getTime() };
            }
            else {
              fresh.pop();
            }
          }
          saveMessages(fresh);
          return fresh;
        });
        return;
      }

      console.error("An error happened in the handling of the chatbot response.", { err });
      setBusy(false);

      setMessages(prevMessages => {
        const lastMessage = prevMessages[prevMessages.length - 1];
        if (lastMessage && lastMessage.role === 'assistant' && (lastMessage.content === '' || lastMessage.content === null)) {
          const fresh = prevMessages.slice(0, -1);
          saveMessages(fresh);
          return fresh;
        }
        if (lastMessage && lastMessage.role === 'assistant' && (lastMessage.isStreaming || lastMessage.isQuerying)) {
          const fresh = [...prevMessages.slice(0, -1),
            { ...lastMessage, isStreaming: false, isQuerying: false, stopped: true, timestamp: new Date().getTime() }];
          saveMessages(fresh);
          return fresh;
        }
        return prevMessages;
      });

      const userMessageIndex = currentMessages.length;
      let textToRetry = null;
      let fileToRetry = null;
      if (userMessageIndex >= 0 && freshMessages[userMessageIndex].role === 'user') {
        const userMessage = freshMessages[userMessageIndex];
        const content = userMessage.content;
        const markdownMatch = content.match(/^(?:\!\[.*?\]\(.*?\)|\[.*?\]\(.*?\))\n(.*)$/s);
        textToRetry = markdownMatch ? markdownMatch[1] : content;
        fileToRetry = lastSentRef.current.file;
      }

      const isRuntimeBug = err instanceof ReferenceError || err instanceof TypeError
        || err instanceof SyntaxError || err instanceof RangeError;
      const shownMessage = ( !isRuntimeBug || debugMode ) ? err.message : null;
      addErrorMessage(shownMessage || __('An error occurred while processing your request. Please try again.'),
        textToRetry ? { text: textToRetry, file: fileToRetry, files: lastSentRef.current.files } : null);
    }
  }, [locked, busy, uploadedFile, uploadedFiles, multiUpload, messages, saveMessages, stream, botId, customId, sessionId, chatId, contextId, atts, inputText, debugMode, restNonce, refreshRestNonce, restUrl]);

  const onSubmitAction = useCallback((forcedText = null) => {
    if (locked) {
      console.warn('AI Engine: Chatbot is locked (e.g., GDPR consent required).');
      return;
    }
    if (isUploading) {
      return;
    }
    const hasFileUploaded = multiUpload
      ? uploadedFiles.some(f => f.uploadedId)
      : !!uploadedFile?.uploadedId;
    if (hasFocusRef && chatbotInputRef) {
      hasFocusRef.current = chatbotInputRef.current?.currentElement &&
        document.activeElement === chatbotInputRef.current.currentElement();
    }
    if (forcedText) {
      onSubmit(forcedText);
    }
    else if (hasFileUploaded || inputText.length >= 0) {
      onSubmit(inputText);
    }
  }, [locked, isUploading, inputText, onSubmit, uploadedFile?.uploadedId, multiUpload, uploadedFiles]);

  const stopGeneration = useCallback(() => {
    if (abortRef.current) {
      abortRef.current.abort();
    }
  }, []);

  const retryLastQuery = useCallback(() => {
    if (lastFailedQuery) {
      setInputText(lastFailedQuery.text);
      if (lastFailedQuery.file) {
        setUploadedFile(lastFailedQuery.file);
      }
      if (lastFailedQuery.files?.length) {
        setUploadedFiles(lastFailedQuery.files);
      }
      setLastFailedQuery(null);
      if (chatbotInputRef?.current?.focusInput) {
        setTimeout(() => {
          chatbotInputRef.current.focusInput();
        }, 100);
      }
    }
  }, [lastFailedQuery, setInputText, chatbotInputRef]);

  return {
    restNonce, restNonceRef, busyNonce, updateToken, refreshRestNonce, sessionId, setSessionId,
    uploadedFile, setUploadedFile, uploadedFiles, setUploadedFiles, isUploading,
    onFileUpload, onUploadFile, resetUploadedFile,
    addUploadedFile, removeUploadedFile, resetUploadedFiles, onMultiFileUpload,
    messages, setMessages, messagesRef, chatId, setChatId, busy, setBusy, error, setError,
    lastFailedQuery, setLastFailedQuery, previousResponseId, setPreviousResponseId, attachmentsOf,
    locked, setLocked, serverReply,
    saveMessages, resetMessages, resetError, addErrorMessage,
    onClear, onSubmit, onSubmitAction, retryLastQuery, stopGeneration,
    canUndoClear, undoClear,
  };
}
```