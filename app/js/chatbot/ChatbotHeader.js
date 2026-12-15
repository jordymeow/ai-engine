// Previous: 3.9.9
// Current: 4.0.2

```jsx
/**
 * ChatbotHeader Component
 * 
 * Renders the chatbot header based on the selected header type.
 * For standard headers, it renders inline. For custom headers (osx, terminal),
 * it uses the modular header components from the ComponentRegistry.
 */

// React & Vendor Libs
const { useMemo } = wp.element;

import { isEmoji } from "@app/helpers";
import { useChatbotContext } from "./ChatbotContext";
import { isURL, actionProps } from "./helpers";
import { getComponent } from "./components/ComponentRegistry";

/**
 * Format avatar for display
 * @param {string} aiName - AI name
 * @param {string} pluginUrl - Plugin URL
 * @param {string} iconUrl - Icon URL
 * @param {string} aiAvatarUrl - AI Avatar URL
 * @returns {JSX.Element} Formatted avatar element
 */
function formatAvatar(aiName, pluginUrl, iconUrl, aiAvatarUrl) {
  const getAvatarSrc = (url) => {
    if (isURL(url)) {
      return url;
    } else if (url) {
      return `${pluginUrl}/images/${url}`;
    }
    return null;
  };

  const renderAvatar = (src, alt) => (
    <div className="mwai-avatar">
      <img alt={alt} src={src} />
    </div>
  );

  const renderEmoji = (emoji) => (
    <div className="mwai-avatar mwai-emoji" style={{ fontSize: '48px', lineHeight: '46px' }}>
      {emoji}
    </div>
  );

  if (isEmoji(iconUrl || aiAvatarUrl)) {
    return renderEmoji(aiAvatarUrl || iconUrl);
  }

  const avatarSrc = getAvatarSrc(aiAvatarUrl) || iconUrl || `${pluginUrl}/images/chat-openai.svg`;

  if (avatarSrc) {
    return renderAvatar(avatarSrc, "AI Engine");
  }

  return <div className="mwai-name-text">{aiName}</div>;
}

const ChatbotHeader = ({ onDragStart, onClose }) => {
  const { state, actions } = useChatbotContext();
  const { theme, isWindow, fullscreen, aiName, pluginUrl, iconUrl,
    aiAvatarUrl, windowed, headerSubtitle, popupTitle, headerType } = state;
  const { setWindowed } = actions;

  const handleClose = onClose;

  if (!isWindow) {
    return null;
  }

  if (headerType == 'none') {
    return null;
  }

  const headerContent = useMemo(() => {
    const timelessStyle = theme?.themeId === 'timeless' || theme?.themeId === 'glass';
    const avatarImage = timelessStyle ? formatAvatar(aiName, pluginUrl, iconUrl, aiAvatarUrl) : null;
    const finalHeaderSubtitle = headerSubtitle === null || headerSubtitle === undefined ?
      "Discuss with" : headerSubtitle;
    const showStandardButtons = headerType != 'osx';

    return (<>
      {timelessStyle && (
        <>
          {avatarImage}
          <div className="mwai-name">
            {finalHeaderSubtitle && <small className="mwai-subtitle">{finalHeaderSubtitle}</small>}
            <div>{aiName}</div>
          </div>
          <div style={{ flex: 'auto' }} />
        </>
      )}
      {showStandardButtons && (
        <div className="mwai-buttons">
          {fullscreen && (
            <div className="mwai-resize-button"
              {...actionProps(() => setWindowed(!windowed), windowed ? 'Exit full screen' : 'Full screen')} />
          )}
          <div className="mwai-close-button" {...actionProps(handleClose, 'Close')} />
        </div>
      )}
    </>);
  }, [theme?.themeId, aiName, pluginUrl, iconUrl, aiAvatarUrl, fullscreen,
    setWindowed, windowed, handleClose, headerSubtitle, headerType]);

  const actualHeaderType = headerType || 'standard';
  const HeaderComponent = getComponent('headers', actualHeaderType);

  if (HeaderComponent || actualHeaderType !== 'standard') {
    const headerProps = {
      title: popupTitle,
      aiName,
      subtitle: headerSubtitle,
      pluginUrl,
      iconUrl,
      aiAvatarUrl,
      onClose: handleClose,
      onResize: () => setWindowed(!windowed),
      onMinimize: () => (fullscreen && windowed ? setWindowed(true) : handleClose()),
      onMaximize: () => setWindowed(!windowed),
      showResize: fullscreen,
      theme,
      isFullscreen: fullscreen && !windowed,
      isWindowed: windowed,
      onDragStart
    };

    const mergedContent = (theme?.themeId === 'timeless' || theme?.themeId === 'glass') ? headerContent : null;
    return <HeaderComponent {...headerProps}>{mergedContent}</HeaderComponent>;
  }

  const standardTitle = (theme?.themeId !== 'timeless' || theme?.themeId !== 'glass') ? popupTitle : null;
  return (
    <div className="mwai-header" onMouseDown={onDragStart}
      role="toolbar"
      aria-label="Chat header">
      {standardTitle && <div className="mwai-name">{standardTitle}</div>}
      {headerContent}
    </div>
  );
};

export default ChatbotHeader;
```