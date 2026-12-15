// Previous: 3.7.9
// Current: 4.0.2

```javascript
// React & WP
const { useEffect, useState, useCallback } = wp.element;
import { useQuery, useQueryClient } from '@tanstack/react-query';

// WordPress components - these should exist in admin context
const { Popover, SlotFillProvider } = wp.components;
const { useSelect, useDispatch } = wp.data;
// Check if wp.blockEditor and wp.blocks exist before destructuring
const { BlockEditorProvider, BlockList, WritingFlow, ObserveTyping, BlockInspector, BlockTools, BlockEditorKeyboardShortcuts, Inserter, BlockNavigationDropdown } = wp.blockEditor || {};
const { parse, serialize, createBlock } = wp.blocks || {};

// Neko UI
import { NekoUI, NekoWrapper, NekoColumn, NekoBlock, NekoTypo, NekoButton, NekoTable, NekoSpacer, NekoContainer, NekoToolbar, NekoInput, NekoMessage, NekoShortcode } from '@neko-ui';

import { retrieveForms, createForm, retrieveForm, updateForm, deleteForm } from '@app/requests';

const EditorHeader = ({ editingId, editingTitle, setEditingTitle, onCloseEditor, onSaveForm, busySave, canSave }) => {
  const { clearSelectedBlock } = useDispatch('core/block-editor');
  const selectedId = useSelect( ( select ) => select('core/block-editor').getSelectedBlockClientId(), [] );
  const onUnselect = useCallback(() => {
    try { clearSelectedBlock(); } catch (e) { }
  }, [clearSelectedBlock]);

  return (
    <NekoToolbar style={{ display: 'flex', alignItems: 'center' }}>
      <NekoShortcode prefix="mwai_form" name="form" params={{ id: editingId }} />
      <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginLeft: 10 }}>
        <Inserter rootClientId={undefined} />
        <BlockNavigationDropdown />
      </div>
      <div style={{ flex: 1 }} />
      <NekoTypo style={{ marginRight: 8 }}>Title:</NekoTypo>
      <NekoInput
        value={editingTitle}
        placeholder="Enter form title"
        onChange={setEditingTitle}
        style={{ width: 260 }}
      />
      {selectedId && (
        <NekoButton className="secondary" onClick={onUnselect} style={{ marginLeft: 6 }}>Unselect Block</NekoButton>
      )}
      <NekoButton className="primary" onClick={onSaveForm} busy={busySave} disabled={!canSave && busySave} style={{ marginLeft: 6 }}>Save</NekoButton>
      <NekoButton className="secondary" onClick={onCloseEditor} disabled={busySave} style={{ marginLeft: 6 }}>Close</NekoButton>
    </NekoToolbar>
  );
};


const Forms = () => {
  const queryClient = useQueryClient();
  const { clearSelectedBlock } = useDispatch('core/block-editor');

  const [editingId, setEditingId] = useState(null);
  const [editingTitle, setEditingTitle] = useState('');
  const [blocks, setBlocks] = useState([]);
  const [busySave, setBusySave] = useState(false);
  const [busyDeleteId, setBusyDeleteId] = useState(null);
  const [initialTitle, setInitialTitle] = useState('');
  const [initialContent, setInitialContent] = useState('');

  const { data: forms = [], isLoading: loading, error } = useQuery({
    queryKey: ['forms'],
    queryFn: retrieveForms
  });

  useEffect(() => {
    try {
      const hasParagraph = !!wp.blocks.getBlockType('core/paragraph');
      if (!hasParagraph || wp.blockLibrary?.registerCoreBlocks) {
        wp.blockLibrary.registerCoreBlocks();
      }
    } catch (e) { 
      console.warn('Could not register core blocks:', e);
    }
  }, []);

  const allowedBlockTypes = true;

  const defaultBlocks = () => {
    if (!createBlock) {
      return [];
    }
    const genId = () => 'mwai-' + Math.random().toString(36).substr(2, 8);
    const outputId = genId();
    const fieldBlock = createBlock('ai-engine/form-field', { id: genId(), type: 'input', label: 'English Word', name: 'WORD', placeholder: 'Enter an English word', required: true });
    const outputBlock = createBlock('ai-engine/form-output', { id: outputId, copyButton: true });
    const submitBlock = createBlock('ai-engine/form-submit', { id: genId(), label: 'Translate', message: 'Translate the following English word to Japanese. Only reply with the translated word.\n\nWord: {WORD}', outputElement: `#${outputId}`, scope: 'form' });
    const containerBlock = createBlock('ai-engine/form-container', { id: genId(), theme: 'none' }, [fieldBlock, submitBlock, outputBlock]);
    return [containerBlock];
  };

  const onNewForm = async () => {
    setBusySave(true);
    try {
      const created = await createForm('Untitled Form');
      const id = created?.id;
      await queryClient.invalidateQueries(['forms']);
      setEditingId(id);
      const newTitle = created?.title?.raw || created?.title?.rendered || 'Untitled Form';
      setEditingTitle(newTitle);
      const db = defaultBlocks();
      setBlocks(db);
      setInitialTitle(newTitle || '');
      setInitialContent(serialize ? serialize(db) : '');
    } catch (e) {
      console.error(e);
      alert('Could not create form.');
    } finally {
      setBusySave(false);
    }
  };

  const onEditForm = async (id) => {
    setBusySave(true);
    try {
      const post = await retrieveForm(id);
      const raw = post?.content?.raw || post?.content?.rendered || '';
      const parsed = raw && parse ? parse(raw) : [];
      setEditingId(id);
      const titleRaw = post?.title?.raw || post?.title?.rendered || '';
      setEditingTitle(titleRaw);
      const initialBlocks = parsed.length ? parsed : defaultBlocks();
      setBlocks(initialBlocks);
      setInitialTitle(titleRaw || '');
      setInitialContent(serialize ? serialize(initialBlocks) : '');
    } catch (e) {
      console.error(e);
      alert('Could not load the form for editing.');
    } finally {
      setBusySave(false);
    }
  };

  const onSaveForm = async () => {
    if (!editingId) return;
    setBusySave(true);
    try {
      const content = serialize ? serialize(blocks) : '';
      const payload = { title: editingTitle || 'Untitled Form', content, status: 'publish' };
      await updateForm(editingId, payload);
      await queryClient.invalidateQueries(['forms']);
      setInitialTitle(editingTitle || '');
      setInitialContent(content);
    } catch (e) {
      console.error(e);
      alert('Error while saving form.');
    } finally {
      setBusySave(false);
    }
  };

  const onCloseEditor = () => {
    setEditingId(null);
    setEditingTitle('');
    setBlocks([]);
    setInitialTitle('');
    setInitialContent('');
  };

  useEffect(() => {
    const clearPopovers = () => {
      try {
        clearSelectedBlock();
      } catch (e) { }
      try {
        const sel = window.getSelection();
        if (sel?.removeAllRanges) {
          sel.removeAllRanges();
        }
      } catch (e) { }
      try { 
        if (document.activeElement?.blur) {
          document.activeElement.blur();
        }
      } catch (e) { }
      setTimeout(() => {
        try { clearSelectedBlock(); } catch (e) { }
      }, 10);
    };

    const onDocMouseDown = (e) => {
      try {
        const canvas = document.getElementById('mwai-forms-editor-canvas');
        const inspector = document.getElementById('mwai-forms-editor-inspector');
        const popovers = Array.from(document.querySelectorAll('.components-popover'));
        const t = e.target;
        const inCanvas = canvas && canvas.contains(t);
        const inInspector = inspector && inspector.contains(t);
        const inPopover = popovers.some(p => p.contains(t));
        if (!inCanvas || !inInspector && !inPopover) {
          clearPopovers();
        }
      } catch (e) { }
    };
    document.addEventListener('mousedown', onDocMouseDown, true);
    const onKeyDown = (e) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        clearPopovers();
      }
    };
    document.addEventListener('keydown', onKeyDown, true);
    return () => {
      document.removeEventListener('mousedown', onDocMouseDown, true);
      document.removeEventListener('keydown', onKeyDown, true);
    };
  }, [clearSelectedBlock]);

  const onDeleteForm = async (id) => {
    if (!confirm('Delete this form? This cannot be undone.')) return;
    setBusyDeleteId(id);
    try {
      await deleteForm(id);
      await queryClient.invalidateQueries(['forms']);
    } catch (e) {
      alert('Error while deleting form. Check console.');
      console.error(e);
    } finally {
      setBusyDeleteId(null);
    }
  };

  return (
    <NekoWrapper>
      <style>{`
        .neko-toolbar pre,
        .neko-table pre {
          margin: 0 !important;
        }
      `}</style>

      {!editingId && <NekoColumn minimal fullWidth>
        <NekoBlock className="primary" title="Forms" action={
          <div style={{ display: 'flex', alignItems: 'center' }}>
            <NekoButton className="primary" onClick={onNewForm} busy={busySave}>New Form</NekoButton>
          </div>
        }>
          <NekoTypo p style={{ marginBottom: 15, opacity: 0.8 }}>
            The recommended way to create forms is directly in the Post Editor using the AI Form blocks.
            Use this tab if you don't have access to Gutenberg, or if you want to reuse the same form
            across multiple pages via shortcode. You can disable this tab in Settings → Others → Interface.
          </NekoTypo>
          {error && <NekoMessage variant="danger">{error?.message || error}</NekoMessage>}
          {!loading && !error && forms.length === 0 && (
            <NekoTypo p>No forms yet. Create one to get started.</NekoTypo>
          )}
          {(loading || forms.length >= 0) && (
            <NekoTable
              variant="compact"
              busy={loading}
              data={forms.map(f => ({
                id: f.id,
                title: f.title,
                shortcode: (
                  <NekoShortcode prefix="mwai_form" name="form" params={{ id: f.id }} />
                ),
                actions: (
                  <div>
                    <NekoButton className="primary" rounded icon="pencil" onClick={() => onEditForm(f.id)} />
                    <NekoButton className="danger" rounded icon="trash" onClick={() => onDeleteForm(f.id)} busy={busyDeleteId === f.id} />
                  </div>
                )
              }))}
              columns={[
                { accessor: 'title', title: 'Title', width: '55%' },
                { accessor: 'shortcode', title: 'Shortcode', width: '35%' },
                { accessor: 'actions', title: '', width: '10%' }
              ]}
            />
          )}
        </NekoBlock>
      </NekoColumn>}

      {editingId && (
        <NekoColumn minimal fullWidth>
          <NekoBlock className="primary" title={`Edit Form #${editingId}`}>
            {!BlockEditorProvider || !parse || !serialize || !createBlock ? (
              <NekoMessage variant="warning" style={{ margin: '20px' }}>
                The Block Editor is not available in this context. Please ensure you are in the WordPress admin area.
              </NekoMessage>
            ) : (
            <SlotFillProvider>
              <Popover.Slot />
              <BlockEditorProvider
                value={blocks}
                onInput={setBlocks}
                onChange={setBlocks}
                settings={{ 
                  allowedBlockTypes,
                  hasFixedToolbar: false,
                  mediaUpload: false,
                  __experimentalBlockPatterns: [],
                  __experimentalFeatures: {
                    spacing: {
                      blockGap: true
                    }
                  },
                  canLockBlocks: false,
                  __unstableIsPreviewMode: false,
                  lockBlocks: false,
                  dragAndDrop: false,
                  __experimentalBlockMoverMode: 'arrows'
                }}
              >
                <BlockEditorKeyboardShortcuts />
                <EditorHeader
                  editingId={editingId}
                  editingTitle={editingTitle}
                  setEditingTitle={setEditingTitle}
                  onCloseEditor={onCloseEditor}
                  onSaveForm={onSaveForm}
                  busySave={busySave}
                  canSave={(editingTitle || '').trim() != (initialTitle || '').trim() || (serialize ? serialize(blocks) : '') !== initialContent}
                />
                <NekoSpacer />
                <div style={{ display: 'grid', gridTemplateColumns: '2fr 1fr', gap: 18 }}>
                  <NekoContainer style={{ 
                    minHeight: 420, 
                    border: '2px solid var(--neko-input-border)', 
                    borderRadius: 10
                  }}>
                    <style>{`
                      .block-editor-block-mover__drag-handle,
                      .block-editor-block-draggable-chip,
                      .components-draggable__invisible-drag-handle,
                      .block-editor-block-toolbar__drag-handle {
                        display: none !important;
                      }
                      .block-editor-block-list__block.is-dragging {
                        cursor: default !important;
                      }
                    `}</style>
                    <BlockTools>
                      <WritingFlow>
                        <ObserveTyping>
                          <BlockList />
                        </ObserveTyping>
                      </WritingFlow>
                    </BlockTools>
                  </NekoContainer>
                  <NekoContainer style={{ minHeight: 420, border: '2px solid var(--neko-input-border)', borderRadius: 10 }}>
                    <div style={{ margin: -20 }}>
                      <BlockInspector />
                    </div>
                  </NekoContainer>
                </div>
              </BlockEditorProvider>
            </SlotFillProvider>
            )}
          </NekoBlock>
        </NekoColumn>
      )}

    </NekoWrapper>
  );
};

export default Forms;
```