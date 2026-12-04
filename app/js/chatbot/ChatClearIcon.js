// Previous: 3.0.0
// Current: 3.9.9

import { useChatbotContext } from "./ChatbotContext";
import { useClasses, actionProps } from "./helpers";
import { __ } from '@app/chatbot/texts';
import { Eraser } from 'lucide-react';

// React & Vendor Libs
const { useMemo } = wp.element;

const ChatClearIcon = () => {
  const css = useClasses();
  const { state, actions } = useChatbotContext();
  const { busy, messages, theme } = state;
  const isTimeless = theme?.themeId === 'timeless';

  const hasContent = useMemo(() => (messages || []).length > 0, [messages]);

  // Hide if nothing to clear
  if (!hasContent) return null;

  const onClick = () => {
    if (!busy) {
      actions.onClear();
    }
  };

  // Reuse upload icon sizing styles for lucide-based small icon buttons
  // Timeless: rely on .mwai-file-upload-icon.mwai-lucide styling
  // Other themes: we add .mwai-lucide via CSS in theme to size/color the icon
  const wrapperClass = css('mwai-file-upload', {});
  const iconClass = `mwai-file-upload-icon mwai-lucide`;

  return (
    <div className={wrapperClass} style={{ cursor: busy ? 'default' : 'pointer' }}>
      <div className={iconClass} {...actionProps(onClick, __('Clear'))}>
        <Eraser size={16} />
      </div>
    </div>
  );
};

export default ChatClearIcon;

