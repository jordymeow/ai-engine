// Previous: 4.0.0
// Current: 4.0.1

```javascript
// React & Vendor Libs
const { useMemo, useState, useEffect, useCallback, useRef, Fragment, isValidElement, cloneElement, createInterpolateElement } = wp.element;
import { MessageSquare, Sparkles, Database, FileText, Bot, ChevronRight } from 'lucide-react';

// NekoUI
import { NekoButton, NekoInput, NekoPage, NekoBlock, NekoContainer, NekoIntro, NekoSettings, NekoSpacer, NekoTypo,
  NekoSelect, NekoOption, NekoTabs, NekoTab, NekoCheckboxGroup, NekoCheckbox, NekoWrapper,
  NekoQuickLinks, NekoLink, NekoColumn, NekoModal, NekoTooltip, NekoMessage, NekoTextArea,
  NekoAccordions, NekoAccordion } from '@neko-ui';

import { nekoFetch } from '@neko-ui';
import { nekoStringify } from '@neko-ui';

import { LicenseBlock } from '@common';
import { checkIntegrity } from '@common/integrity-checker';
import { apiUrl, prefix, domain, isRegistered, isPro, restNonce, restUrl,
  options as defaultOptions, fallbackModels, integrations } from '@app/settings';
import i18n from '@root/i18n';
import { OptionsCheck, toHTML, useModels, formatWithLink, formatWithLinks, hasTag, hasAiEnvIssues, knowledgeEnvNeedsEmbeddingsModel } from '@app/helpers-admin';
import { AiNekoHeader } from '@app/styles/CommonStyles';
import FineTunes from '@app/screens/finetunes/Finetunes';
import Moderation from '@app/screens/misc/Moderation';
import Embeddings from '@app/screens/embeddings/Embeddings';
import ConfirmModal from '@app/components/ConfirmModal';
import AdminErrorBoundary from '@app/components/AdminErrorBoundary';
import SetupAssistant from '@app/components/SetupAssistant';
import { openSetupAssistant, closeSetupAssistant } from '@app/helpers/setupAssistantState';
import useSetupAssistant from '@app/helpers/useSetupAssistant';
import DashboardCards from '@app/components/DashboardCards';
import FeatureShowcase, { isFeatureShowcaseDismissed, resetFeatureShowcase } from '@app/components/FeatureShowcase';
import Discussions from '@app/screens/discussions/Discussions';
import Chatbots from './chatbots/Chatbots';
import Insights from '@app/screens/queries/Insights';
import DevToolsTab from './settings/DevToolsTab';
import EmbeddingsEnvironmentsSettings from './embeddings/Environments';
import AIEnvironmentsSettings from './ai/Environments';
import MCPServersSettings from './orchestration/MCPServers';
import MCPFunctions from '@app/components/MCPFunctions';
import MCPConnectedApps from '@app/components/MCPConnectedApps';
import MCPConnectCard from '@app/components/MCPConnectCard';
import MCPFleet from '@app/components/MCPFleet';
import MCPUsage, { MCPTabStyles } from '@app/components/MCPUsage';
import MCPBoard from '@app/components/MCPBoard';
import MCPHistory from '@app/components/MCPHistory';
import SettingsBackups from '@app/components/SettingsBackups';
import WorkspaceMobile from '@app/components/WorkspaceMobile';
import CopyableField from '@app/components/CopyableField';
import ModelsApiGuide from '@app/components/ModelsApiGuide';
import Transcription from './misc/Transcription';
import Search from './misc/Search';
import Assistants from './assistants/Assistants';
import Forms from './forms/Forms';
import { retrieveChatbots, retrieveOptions, retrieveThemes, saveChatbot, updateThemes } from '@app/requests';
import Addons from './Addons';
import { OpenAiIcon } from '@app/helpers-admin';
import { MCP_SET_TOOLS } from '@app/helpers/mcpToolSets';
import { getNativeMcpGuide } from '@app/helpers/nativeGuides';

const { __, _n, sprintf } = wp.i18n;

const defaultEnvironmentSections = [
  { envKey: 'ai_default_env', modelKey: 'ai_default_model', fallbackKey: 'default' },
  { envKey: 'ai_fast_default_env', modelKey: 'ai_fast_default_model', fallbackKey: 'fast' },
  { envKey: 'ai_embeddings_default_env', modelKey: 'ai_embeddings_default_model', fallbackKey: 'embeddings' },
  { envKey: 'ai_vision_default_env', modelKey: 'ai_vision_default_model', fallbackKey: 'vision' },
  { envKey: 'ai_images_default_env', modelKey: 'ai_images_default_model', fallbackKey: 'images' },
  { envKey: 'ai_audio_default_env', modelKey: 'ai_audio_default_model', fallbackKey: 'audio' },
  { envKey: 'ai_json_default_env', modelKey: 'ai_json_default_model', fallbackKey: 'json' }
];

const proOptions = [
  'module_forms',
  'module_statistics',
  'module_embeddings',
  'module_assistants',
  'module_orchestration',
  'module_cross_site',
  'module_models_api',
  'mcp_plugins',
  'mcp_themes',
  'mcp_database',
  'mcp_aiengine',
  'mcp_woocommerce',
  'mcp_builders_edit',
  'mcp_polylang',
  'mcp_wpml',
  'mcp_beast'
];

const LEGACY_TAB_NAMES = { embeddings: 'knowledge', queries: 'insights' };

const MODULE_TABS = {
  chatbots: { option: 'module_chatbots', name: i18n.COMMON.CHATBOT },
  knowledge: { option: 'module_embeddings', name: i18n.COMMON.KNOWLEDGE },
  search: { option: 'module_search', name: i18n.COMMON.SEARCH },
  forms: { option: 'module_forms', name: i18n.COMMON.FORMS },
  mcp: { option: 'module_mcp', name: 'MCP' },
  insights: { option: 'module_statistics', name: i18n.COMMON.INSIGHTS },
  finetunes: { option: 'module_finetunes', name: i18n.COMMON.FINETUNES },
  moderation: { option: 'module_moderation', name: i18n.COMMON.MODERATION },
  transcription: { option: 'module_transcription', name: i18n.COMMON.TRANSCRIPTION },
  devtools: { option: 'module_devtools', name: i18n.COMMON.DEV_TOOLS }
};

let requestedTabChecked = false;
let requestedHiddenModule = null;

const resolveRequestedTab = () => {
  if (requestedTabChecked) {
    return requestedHiddenModule;
  }
  requestedTabChecked = true;
  try {
    const url = new URL(window.location.href);
    let tab = url.searchParams.get('nekoTab');
    if (tab === 'settings' && url.searchParams.get('mwaiSection') === 'mcp') {
      tab = 'mcp';
      url.searchParams.set('nekoTab', tab);
      url.searchParams.delete('mwaiSection');
      window.history.replaceState({}, '', url.toString());
    }
    if (tab && LEGACY_TAB_NAMES[tab]) {
      tab = LEGACY_TAB_NAMES[tab];
      url.searchParams.set('nekoTab', tab);
      window.history.replaceState({}, '', url.toString());
    }
    const gated = tab ? MODULE_TABS[tab] : null;
    if (gated && !defaultOptions?.[gated.option]) {
      requestedHiddenModule = gated.name;
      url.searchParams.set('nekoTab', 'modules');
      window.history.replaceState({}, '', url.toString());
    }
  }
  catch (e) {
  }
  return requestedHiddenModule;
};

const guardTabs = (tabs) => [].concat(tabs.props.children).map(tab => isValidElement(tab)
  ? cloneElement(tab, {}, <AdminErrorBoundary scope="tab">
    {tab.props.children}
  </AdminErrorBoundary>)
  : tab);

const Settings = () => {
  const hiddenModule = resolveRequestedTab();
  const [ options, setOptions ] = useState(defaultOptions);
  const baseUrl = restUrl.replace('/wp-json', '');
  const [ mcpModal, setMcpModal ] = useState(() => new URLSearchParams(window.location.search).get('runwp_code') ? 'connections' : null);
  const [ settingsSection, setSettingsSection ] = useState(() => {
    const requested = new URLSearchParams(window.location.search).get('mwaiSection');
    if (requested) { return requested; }
    try { return localStorage.getItem('mwai_settings_section') || 'ai'; }
    catch (e) { return 'ai'; }
  });
  const [ error, setError ] = useState(null);
  const [ busyAction, setBusyAction ] = useState(false);
  const [ resetSettingsModal, setResetSettingsModal ] = useState(false);
  const [ maintenanceMessage, setMaintenanceMessage ] = useState(null);
  const [ busyEmbeddingsSearch, setBusyEmbeddingsSearch ] = useState(false);
  const [ busySyncSettings, setBusySyncSettings ] = useState(false);
  const [ curlModal, setCurlModal ] = useState({ isOpen: false, command: '', title: '' });
  const [ integrityFailed, setIntegrityFailed ] = useState(false);
  const [ envSection, setEnvSection ] = useState('default');
  const { state: tourState, isOpen: assistantOpen } = useSetupAssistant();
  const showAssistant = openSetupAssistant;
  const hideAssistant = closeSetupAssistant;
  const [ tourTab, setTourTab ] = useState(() => new URLSearchParams(window.location.search).get('nekoTab') || 'dashboard');
  const onTourTabChange = useCallback((index, tab) => setTourTab(tab.key), []);
  const [ showcaseDismissed, setShowcaseDismissed ] = useState(() => isFeatureShowcaseDismissed());

  const [ mcpSelfTest, setMcpSelfTest ] = useState(null);
  const [ mcpSelfTestBusy, setMcpSelfTestBusy ] = useState(false);
  const runMcpSelfTest = useCallback(async () => {
    setMcpSelfTestBusy(true);
    try {
      const result = await nekoFetch(`${apiUrl}/mcp/self_test`, { method: 'POST', nonce: restNonce });
      setMcpSelfTest(result);
    }
    catch (err) {
      setMcpSelfTest({ success: false, verdict: 'error', message: err?.message || __( 'Self-test request failed.', 'ai-engine' ) });
    }
    finally {
      setMcpSelfTestBusy(false);
    }
  }, []);

  const module_suggestions = options?.module_suggestions;
  const module_advisor = options?.module_advisor;
  const module_assistant = options?.module_assistant;
  const module_forms = options?.module_forms;
  const module_finetunes = options?.module_finetunes;
  const module_statistics = options?.module_statistics;
  const module_playground = options?.module_playground;
  const module_generator_content = options?.module_generator_content;
  const module_generator_images = options?.module_generator_images;
  const module_generator_videos = options?.module_generator_videos;
  const module_moderation = options?.module_moderation;
  const module_embeddings = options?.module_embeddings;
  const module_assistants = options?.module_assistants;
  const module_transcription = options?.module_transcription;
  const module_devtools = options?.module_devtools;
  const module_chatbots = options?.module_chatbots;
  const module_search = options?.module_search;
  const module_library_search = options?.module_library_search;
  const module_orchestration = options?.module_orchestration;
  const module_cross_site = options?.module_cross_site;
  const module_models_api = options?.module_models_api;
  const module_workspace = options?.module_workspace;
  const workspace_image = options?.workspace_image;
  const workspace_web_search = options?.workspace_web_search;
  const workspace_wp_tools = options?.workspace_wp_tools;
  const workspace_mcp = options?.workspace_mcp;
  const workspace_functions = options?.workspace_functions;
  const workspace_knowledge = options?.workspace_knowledge;
  const forms_editor = options?.forms_editor;

  const ai_envs = useMemo(() => options?.ai_envs ? options?.ai_envs : [], [options]);
  const mcp_envs = useMemo(() => options?.mcp_envs ? options?.mcp_envs : [], [options]);
  const ai_fast_default_env = options?.ai_fast_default_env;
  const ai_fast_default_model = options?.ai_fast_default_model;
  const ai_default_env = options?.ai_default_env;
  const ai_default_model = options?.ai_default_model;
  const ai_vision_default_env = options?.ai_vision_default_env;
  const ai_vision_default_model = options?.ai_vision_default_model;
  const ai_embeddings_default_env = options?.ai_embeddings_default_env;
  const ai_embeddings_default_model = options?.ai_embeddings_default_model;

  const ai_images_default_env = options?.ai_images_default_env;
  const ai_images_default_model = options?.ai_images_default_model;
  const ai_images_default_quality = options?.ai_images_default_quality;
  const ai_audio_default_env = options?.ai_audio_default_env;
  const ai_audio_default_model = options?.ai_audio_default_model;
  const ai_json_default_env = options?.ai_json_default_env;
  const ai_json_default_model = options?.ai_json_default_model;
  const ai_streaming = options?.ai_streaming;
  const google_use_standard_api = options?.google_use_standard_api;
  const privacy_first = options?.privacy_first;

  const embeddings_envs = options?.embeddings_envs ? options?.embeddings_envs : [];
  const embeddings_default_env = options?.embeddings_default_env;
  const syntax_highlight = options?.syntax_highlight;
  const event_logs = options?.event_logs;
  const chatbot_discussions = options?.chatbot_discussions;
  const chatbot_gdpr_consent = options?.chatbot_gdpr_consent;
  const chatbot_gdpr_text = options?.chatbot_gdpr_text;
  const chatbot_gdpr_button = options?.chatbot_gdpr_button;
  const speech_recognition = options?.speech_recognition;
  const speech_synthesis = options?.speech_synthesis;
  const public_api = options?.public_api;
  const statistics_data = options?.statistics_data;
  const statistics_forms_data = options?.statistics_forms_data;
  const intro_message = options?.intro_message;
  const context_max_length = options?.context_max_length;
  const banned_ips = options?.banned_ips;
  const banned_words = options?.banned_words;
  const ignore_word_boundaries = options?.ignore_word_boundaries;
  const custom_languages = options?.custom_languages || [];
  const admin_bar = options?.admin_bar ?? ['settings'];
  const resolve_shortcodes = options?.resolve_shortcodes;
  const clean_uninstall = options?.clean_uninstall;

  const { completionModels } = useModels(options);
  const { completionModels: defaultModels } = useModels(options, options?.ai_default_env);
  const { completionModels: fastModels } = useModels(options, options?.ai_fast_default_env);
  const { visionModels } = useModels(options, options?.ai_vision_default_env);
  const { audioModels } = useModels(options, options?.ai_audio_default_env);
  const { jsonModels } = useModels(options, options?.ai_json_default_env);
  const { imageModels } = useModels(options, options?.ai_images_default_env);
  const { embeddingsModels } = useModels(options, options?.ai_embeddings_default_env);

  const ai_envs_with_embeddings = useMemo(() => {
    if (!ai_envs || !options?.ai_engines) return [];

    return ai_envs.filter(aiEnv => {
      if (aiEnv.type === 'azure') {
        const hasEmbeddingDeployment = aiEnv.deployments?.some(d =>
          d.model?.includes('embedding') ||
          d.model?.includes('ada')
        );
        return hasEmbeddingDeployment;
      }

      const dynamicModels = (options?.ai_models || []).filter(
        m => m.type === aiEnv.type && (m.envId === aiEnv.id || !m.envId)
      );
      if (dynamicModels.some(model => hasTag(model, 'embedding'))) {
        return true;
      }

      const engine = options.ai_engines.find(eng => eng.type === aiEnv.type);
      if (!engine || !engine.models) return false;

      const hasEmbeddingModels = engine.models.some(model =>
        hasTag(model, 'embedding')
      );

      return hasEmbeddingModels;
    });
  }, [ai_envs, options]);

  const defaultEmbeddingsModel = useMemo(() => {
    return embeddingsModels.find(x => x.model === ai_embeddings_default_model);
  }, [embeddingsModels, ai_embeddings_default_model]);

  const defaultEmbeddingsAiEnv = useMemo(() => {
    if (!ai_embeddings_default_env) return null;
    return ai_envs.find(x => x.id === ai_embeddings_default_env);
  }, [ai_envs, ai_embeddings_default_env]);

  const isOpenAIDefaultEmbeddings = defaultEmbeddingsAiEnv?.type === 'openai';

  const embeddingsDimensionOptions = useMemo(() => {
    if (!defaultEmbeddingsModel) return [];

    const rawDims = defaultEmbeddingsModel?.dimensions;
    if (!rawDims) return [];

    const isMatryoshka = hasTag(defaultEmbeddingsModel, 'matryoshka');

    const maxDimension = Array.isArray(rawDims) ? rawDims[0] : rawDims;

    if (isMatryoshka && maxDimension) {
      const matryoshkaDimensions = [3072, 2048, 1536, 1024, 768, 512];
      return matryoshkaDimensions.filter(dim => dim < maxDimension);
    }

    return Array.isArray(rawDims) ? rawDims : [rawDims];
  }, [defaultEmbeddingsModel]);

  const isEnvConfigured = (envValue, modelValue, modelsList) => {
    if (!envValue || !modelValue) return false;
    if (!modelsList || modelsList.length === 0) return false;
    return modelsList.some(m => m.model == modelValue);
  };

  const busy = busyAction;

  const updateOptions = useCallback(async (newOptions) => {
    try {
      if (nekoStringify(newOptions) === nekoStringify(options)) {
        return;
      }
      const changes = Object.keys(newOptions).reduce((acc, key) => {
        if (nekoStringify(newOptions[key]) !== nekoStringify(options?.[key])) { acc[key] = newOptions[key]; }
        return acc;
      }, {});
      if (!Object.keys(changes).length) {
        return;
      }
      setBusyAction(true);
      const response = await nekoFetch(`${apiUrl}/settings/update`, {
        method: 'POST',
        nonce: restNonce,
        json: { changes }
      });
      setOptions(response.options);
    }
    catch (err) {
      console.error(i18n.ERROR.UPDATING_OPTIONS, err?.message ?
        { message: err.message, options, newOptions } : { err, options, newOptions });
      setError(<>
        <div>{i18n.ERROR.UPDATING_OPTIONS}</div>
        {err?.message && <div style={{ margin: '5px 0' }}><b>{err.message}</b></div>}
        <small>{toHTML(i18n.ERROR.CHECK_YOUR_CONSOLE)}</small>
      </>);
    }
    finally {
      setBusyAction(false);
    }
  }, [options]);

  const getModelsForEnv = useCallback((envId, fallbackKey) => {
    if (!envId) return [];
    const env = ai_envs.find(x => x.id === envId);
    if (!env) return [];

    let models = [];

    const dynamicModels = options?.ai_models?.filter(m =>
      m.type === env.type && (!m.envId || m.envId === env.id)
    ) ?? [];

    if (dynamicModels.length > 0) {
      models = dynamicModels;
    } else {
      const engine = options?.ai_engines?.find(e => e.type === env.type);
      models = engine?.models ?? [];
    }

    if (!models.length) return [];

    switch (fallbackKey) {
      case 'embeddings':
        return models.filter(m => hasTag(m, 'embedding'));
      case 'vision':
        return models.filter(m => hasTag(m, 'vision'));
      case 'images':
        return models.filter(m => hasTag(m, 'image'));
      case 'audio':
        return models.filter(m => hasTag(m, 'audio'));
      case 'json':
        return models.filter(m => hasTag(m, 'json'));
      default:
        return models.filter(m => hasTag(m, 'chat') || hasTag(m, 'completion'));
    }
  }, [ai_envs, options?.ai_engines, options?.ai_models]);

  const performChecksRanRef = useRef(false);

  useEffect(() => {
    if (performChecksRanRef.current) {
      return;
    }

    const performChecks = async () => {
      let updatesNeeded = false;
      const newOptions = { ...options };

      defaultEnvironmentSections.forEach(({ envKey, modelKey, fallbackKey }) => {
        const defaultModel = fallbackModels[fallbackKey];

        const validEnvs = fallbackKey === 'embeddings' ? ai_envs_with_embeddings : ai_envs;

        let envExistsInValidList = false;
        if (options[envKey]) {
          envExistsInValidList = !!validEnvs.find(x => x.id === options[envKey]);
        }

        if (!envExistsInValidList) {
          const foundEnv = validEnvs.find(x => x?.type === 'openai');
          if (foundEnv) {
            if (newOptions[envKey] !== foundEnv.id || newOptions[modelKey] !== defaultModel) {
              console.warn(`Updating ${envKey} and ${modelKey} to ${foundEnv.id} and ${defaultModel}`);
              updatesNeeded = true;
              newOptions[envKey] = foundEnv.id;
              newOptions[modelKey] = defaultModel;
            }
          }
          else {
            const needsEnvReset = options[envKey] !== null && options[envKey] !== '';
            const needsModelReset = options[modelKey] !== null && options[modelKey] !== '';
            const needsDimensionsReset = modelKey === 'ai_embeddings_default_model' &&
              options.ai_embeddings_default_dimensions !== null && options.ai_embeddings_default_dimensions !== '';

            if (needsEnvReset || needsModelReset || needsDimensionsReset) {
              console.warn(`No valid environment for ${envKey}, resetting to null`);
              updatesNeeded = true;
              newOptions[envKey] = null;
              newOptions[modelKey] = null;
              if (modelKey === 'ai_embeddings_default_model') {
                newOptions.ai_embeddings_default_dimensions = null;
              }
            }
          }
        }

        if (modelKey === 'ai_embeddings_default_model' && newOptions[modelKey]) {
          const dimensions = newOptions?.ai_embeddings_default_dimensions || null;
          if (dimensions !== null) {
            const model = embeddingsModels.find(x => x.model === newOptions[modelKey]);
            if (model) {
              const isMatryoshka = hasTag(model, 'matryoshka');
              const rawDims = model?.dimensions;
              let validDimensions = !rawDims ? [] : (Array.isArray(rawDims) ? rawDims : [rawDims]);

              const maxDimension = Array.isArray(rawDims) ? rawDims[0] : rawDims;
              if (isMatryoshka && maxDimension) {
                const matryoshkaDimensions = [3072, 2048, 1536, 1024, 768, 512];
                validDimensions = matryoshkaDimensions.filter(dim => dim <= maxDimension);
              }

              if (!validDimensions.includes(parseInt(dimensions))) {
                const newDimensions = validDimensions[0] || null;
                if (newDimensions !== null) {
                  newOptions.ai_embeddings_default_dimensions = newDimensions;
                  console.warn(`Updating embeddings default dimensions to ${newDimensions}`);
                  updatesNeeded = true;
                }
              }
            }
          }
        }
      });

      if (updatesNeeded) {
        performChecksRanRef.current = true;
        await updateOptions(newOptions);
      }
    };

    performChecks();
  }, [ai_envs, ai_envs_with_embeddings, options, updateOptions, embeddingsModels, fallbackModels]);

  const refreshOptions = async () => {
    setBusyAction(true);
    try {
      const options = await retrieveOptions();
      setOptions(options);
    }
    catch (err) {
      console.error(i18n.ERROR.GETTING_OPTIONS, err?.message ? { message: err.message } : { err });
      setError(<>
        <div>{i18n.ERROR.GETTING_OPTIONS}</div>
        {err?.message && <div style={{ margin: '5px 0' }}><b>{err.message}</b></div>}
        <small>{toHTML(i18n.ERROR.CHECK_YOUR_CONSOLE)}</small>
      </>);
    }
    finally {
      setBusyAction(false);
    }
  };

  const updateOption = async (value, id) => {
    const newOptions = { ...options, [id]: value };
    await updateOptions(newOptions);
  };

  const updateEmbeddingsSearchOption = async (value) => {
    setBusyEmbeddingsSearch(true);
    try {
      await updateOption(value, 'embeddings_settings');
    } finally {
      setBusyEmbeddingsSearch(false);
    }
  };

  const updateSyncSettings = async (value) => {
    setBusySyncSettings(true);
    try {
      await updateOption(value, 'embeddings');
    } finally {
      setBusySyncSettings(false);
    }
  };

  const updateVectorDbEnvironment = async (id, updatedValue) => {
    const updatedEnvironments = embeddings_envs.map(env => {
      if (env.id === id) {
        return { ...env, ...updatedValue };
      }
      return env;
    });
    updateOption(updatedEnvironments, 'embeddings_envs');
  };

  const updateAIEnvironment = async (id, updatedValue) => {
    const updatedEnvironments = ai_envs.map(env => {
      if (env.id === id) {
        return { ...env, ...updatedValue };
      }
      return env;
    });
    updateOption(updatedEnvironments, 'ai_envs');
  };

  const updateMCPServer = async (id, updatedValue) => {
    const updatedServers = mcp_envs.map(server => {
      if (server.id === id) {
        return { ...server, ...updatedValue };
      }
      return server;
    });
    updateOption(updatedServers, 'mcp_envs');
  };

  const onResetSettings = async () => {
    setResetSettingsModal(false);
    setBusyAction(true);
    try {
      await nekoFetch(`${apiUrl}/settings/reset`, { method: 'POST', nonce: restNonce });
      alert(__( 'Settings reset. The page will now reload to reflect the changes.', 'ai-engine' ));
      window.location.reload();
    }
    catch (err) {
      alert(__( 'Error while resetting settings. Please check your console.', 'ai-engine' ));
      console.log(err);
    }
    finally {
      setBusyAction(false);
    }
  };

  const onExportSettings = async () => {
    setBusyAction('exportSettings');
    try {
      const chatbots = await retrieveChatbots();
      const themes = await retrieveThemes();
      const options = await retrieveOptions();
      const data = { chatbots, themes, options };
      const blob = new Blob([nekoStringify(data)], { type: 'application/json' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      const today = new Date();
      const filename = `ai-engine-${today.getFullYear()}-${today.getMonth() + 1}-${today.getDate()}.json`;
      link.setAttribute('download', filename);
      link.click();
    }
    catch (err) {
      alert(__( 'Error while exporting settings. Please check your console.', 'ai-engine' ));
      console.log(err);
    }
    finally {
      setBusyAction(false);
    }
  };

  const importOptions = async (imported, onRefused = () => {}) => {
    const changes = Object.keys(imported).filter(key => nekoStringify(imported[key]) !== nekoStringify(options?.[key]));
    const send = async (keys) => {
      const res = await nekoFetch(`${apiUrl}/settings/update`, {
        method: 'POST', nonce: restNonce,
        json: { changes: keys.reduce((acc, key) => ({ ...acc, [key]: imported[key] }), {}) }
      });
      if (!res?.success) { throw new Error(res?.message || 'refused'); }
    };
    const batches = [];
    let batch = [], size = 0;
    for (const key of changes) {
      const length = nekoStringify(imported[key])?.length ?? 0;
      if (batch.length && size + length > 40000) { batches.push(batch); batch = []; size = 0; }
      batch.push(key);
      size += length;
    }
    if (batch.length) { batches.push(batch); }
    const failed = [];
    for (const keys of batches) {
      try { await send(keys); }
      catch (err) {
        for (const key of keys) {
          try { await send([ key ]); }
          catch (e) { failed.push(key); onRefused(e); console.error(`[AI Engine] Could not import the option "${key}".`, e); }
        }
      }
    }
    return failed;
  };

  const importChatbots = async (imported, onRefused = () => {}) => {
    const current = (await retrieveChatbots()) || [];
    const currentIds = current.map(bot => bot.botId);
    const importedIds = imported.map(bot => bot?.botId).filter(Boolean);
    const failed = [];
    for (const bot of imported) {
      if (!bot?.botId) { continue; }
      try {
        await saveChatbot(currentIds.includes(bot.botId) ? 'replace' : 'create', bot.botId, { chatbot: bot });
      }
      catch (err) {
        failed.push(bot.name || bot.botId);
        onRefused(err);
        console.error(`[AI Engine] Could not import the chatbot "${bot.botId}".`, err);
      }
    }
    if (failed.length) { return failed; }
    for (const botId of currentIds) {
      if (botId !== 'default' && !importedIds.includes(botId)) {
        try { await saveChatbot('delete', botId); }
        catch (err) {
          failed.push(current.find(bot => bot.botId === botId)?.name || botId);
          onRefused(err);
          console.error(`[AI Engine] Could not remove the chatbot "${botId}".`, err);
        }
      }
    }
    return failed;
  };

  const onImportSettings = () => {
    const fileInput = document.createElement('input');
    fileInput.type = 'file';
    fileInput.accept = 'application/json';
    fileInput.onchange = (e) => {
      const file = e.target.files[0];
      if (!file) {
        return;
      }
      const reader = new FileReader();
      reader.onload = async (e) => {
        setBusyAction('importSettings');
        const done = [];
        let tooLarge = false;
        const onRefused = (err) => { tooLarge = tooLarge || /\b413\b|Entity Too Large/i.test(err?.message || ''); };
        try {
          let data = null;
          try { data = JSON.parse(e.target.result); }
          catch (err) { throw new Error(__( 'This file is not valid JSON.', 'ai-engine' )); }
          const { chatbots, themes, options: importedOptions } = data || {};
          const hasOptions = importedOptions && typeof importedOptions === 'object' && !Array.isArray(importedOptions);
          if (!Array.isArray(chatbots) && !Array.isArray(themes) && !hasOptions) {
            throw new Error(__( 'This file does not look like an AI Engine settings export.', 'ai-engine' ));
          }
          if (Array.isArray(chatbots)) {
            const failedBots = await importChatbots(chatbots, onRefused);
            if (failedBots.length) {
              throw new Error(sprintf( __( 'these chatbots were refused by the server: %1$s', 'ai-engine' ), failedBots.join(', ') ));
            }
            done.push(__( 'chatbots', 'ai-engine' ));
          }
          if (Array.isArray(themes)) {
            await updateThemes(themes);
            done.push(__( 'themes', 'ai-engine' ));
          }
          if (hasOptions) {
            const failed = await importOptions(importedOptions, onRefused);
            if (failed.length) {
              throw new Error(sprintf( __( 'these settings were refused by the server: %1$s', 'ai-engine' ), failed.join(', ') ));
            }
          }
          alert(__( 'Settings imported. The page will now reload to reflect the changes.', 'ai-engine' ));
          window.location.reload();
        }
        catch (err) {
          console.error('[AI Engine] Import failed.', err);
          let message = sprintf( __( 'The settings could not be imported completely: %1$s.', 'ai-engine' ), err?.message || __( 'unknown error', 'ai-engine' ) );
          if (done.length) {
            message += ' ' + sprintf( __( 'Imported before the error: %1$s.', 'ai-engine' ), done.join(', ') );
          }
          onRefused(err);
          if (tooLarge) {
            message += ' ' + __( 'Your web server refuses requests over a certain size. Ask your host to raise that limit (on nginx: client_max_body_size), then import again.', 'ai-engine' );
          }
          alert(message);
          setBusyAction(false);
        }
      };
      reader.readAsText(file);
    };
    fileInput.click();
  };

  useEffect(() => {
    const paused = options?.pro_modules_paused ?? [];
    if (!isRegistered) {
      const toPause = proOptions.filter(option => options?.[option]);
      if (toPause.length) {
        const newOptions = { ...options, pro_modules_paused: [...new Set([...paused, ...toPause])] };
        toPause.forEach(option => { newOptions[option] = false; });
        updateOptions(newOptions);
      }
    }
    else if (paused.length) {
      const newOptions = { ...options, pro_modules_paused: [] };
      paused.forEach(option => { newOptions[option] = true; });
      updateOptions(newOptions);
    }
  }, []);

  useEffect(() => {
    try { localStorage.setItem('mwai_settings_section', settingsSection); }
    catch (e) { }
    const url = new URL(window.location.href);
    if (url.searchParams.has('mwaiSection')) {
      url.searchParams.set('mwaiSection', settingsSection);
      window.history.replaceState({}, '', url.toString());
    }
  }, [settingsSection]);

  useEffect(() => {
    if (!ai_streaming && event_logs) {
      updateOption(false, 'event_logs');
    }
  }, [ai_streaming, event_logs, updateOption]);

  useEffect(() => {
    const isValidSection = () => {
      if (settingsSection === 'ai' || settingsSection === 'files' ||
          settingsSection === 'php_api' || settingsSection === 'others' ||
          settingsSection === 'addons') {
        return true;
      }
      if (settingsSection === 'rest_api' && public_api) return true;
      if (settingsSection === 'chatbot' && module_chatbots) return true;
      if (settingsSection === 'workspace' && module_workspace) return true;
      if (settingsSection === 'knowledge' && module_embeddings) return true;
      if (settingsSection === 'orchestration' && module_orchestration) return true;
      if (settingsSection === 'assistants' && module_assistants) return true;
      return false;
    };

    if (!isValidSection()) {
      setSettingsSection('ai');
    }
  }, [settingsSection, module_chatbots, module_workspace, module_embeddings, module_orchestration, module_assistants, public_api]);

  useEffect(() => {
    if (!isPro) {
      return;
    }
    const isValid = checkIntegrity();
    if (!isValid) {
      setIntegrityFailed(true);
    }
  }, [isPro]);

  const jsxAiCopilot =
    <NekoSettings title={i18n.COMMON.AI_COPILOT}>
      <NekoCheckbox name="module_suggestions" label={i18n.COMMON.ENABLE} value="1"
        checked={module_suggestions}
        description={i18n.COMMON.AI_COPILOT_HELP}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxAdvisors =
    <NekoSettings title={i18n.COMMON.ADVISOR}>
      <NekoCheckboxGroup max="1">
        <NekoCheckbox name="module_advisor" label={i18n.COMMON.ENABLE} value="1"
          checked={module_advisor}
          description={i18n.HELP.ADVISOR}
          onChange={updateOption} />
      </NekoCheckboxGroup>
    </NekoSettings>;

  const jsxEditorAssistant =
    <NekoSettings title={i18n.COMMON.EDITOR_ASSISTANT}>
      <NekoCheckboxGroup max="1">
        <NekoCheckbox name="module_assistant" label={i18n.COMMON.ENABLE} value="1"
          checked={module_assistant}
          description={i18n.COMMON.EDITOR_ASSISTANT_HELP}
          onChange={updateOption} />
      </NekoCheckboxGroup>
    </NekoSettings>;

  const jsxGenerators =
    <NekoSettings title={i18n.COMMON.GENERATORS}>
      <NekoCheckboxGroup max="1">
        <NekoCheckbox name="module_generator_content" label={i18n.COMMON.CONTENT_GENERATOR} value="1" checked={module_generator_content}
          description={i18n.COMMON.CONTENT_GENERATOR_HELP}
          onChange={updateOption} />
        <NekoCheckbox name="module_generator_images" label={i18n.COMMON.IMAGES_GENERATOR} value="1" checked={module_generator_images}
          description={i18n.COMMON.IMAGES_GENERATOR_HELP}
          onChange={updateOption} />
        <NekoCheckbox name="module_generator_videos" label={__( 'Videos Generator', 'ai-engine' )} value="1" checked={module_generator_videos}
          description={__( 'Generate videos from text prompts with Sora and compatible models.', 'ai-engine' )}
          onChange={updateOption} />
      </NekoCheckboxGroup>
    </NekoSettings>;

  const jsxPlayground =
    <NekoSettings title={i18n.COMMON.PLAYGROUND}>
      <NekoCheckbox name="module_playground" label={i18n.COMMON.ENABLE} value="1"
        checked={module_playground}
        description={i18n.COMMON.PLAYGROUND_HELP}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxForms =
    <NekoSettings title={i18n.COMMON.FORMS}>
      <NekoCheckbox name="module_forms" label={i18n.COMMON.ENABLE} value="1"
        checked={module_forms} requirePro={true} isPro={isRegistered}
        description={i18n.COMMON.FORMS_HELP}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxSearch =
    <NekoSettings title={i18n.COMMON.SEARCH}>
      <NekoCheckbox name="module_search" label={i18n.COMMON.ENABLE} value="1"
        checked={module_search}
        description={i18n.COMMON.SEARCH_HELP}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxLibrarySearch =
    <NekoSettings title={__( 'Library Search', 'ai-engine' )}>
      <NekoCheckbox name="module_library_search" label={i18n.COMMON.ENABLE} value="1"
        checked={module_library_search}
        disabled={!module_embeddings}
        description={__( 'Semantic image search across the Media Library, powered by vision embeddings.', 'ai-engine' )}
        onChange={updateOption} />
      {module_library_search && module_embeddings && <>
        <NekoSpacer tiny />
        <NekoSelect scrolldown name="library_search_env_id"
          description={__( 'Search results come from this environment. It should only contain embeddings linked to media.', 'ai-engine' )}
          value={options?.library_search_env_id || ''}
          onChange={updateOption}>
          {embeddings_envs.map(env =>
            <NekoOption key={env.id} value={env.id} label={env.name} />
          )}
        </NekoSelect>
      </>}
    </NekoSettings>;

  const jsxFinetunes =
    <NekoSettings title={i18n.COMMON.FINETUNES}>
      <NekoCheckbox name="module_finetunes" label={i18n.COMMON.ENABLE} value="1"
        checked={module_finetunes}
        description={<><OpenAiIcon disabled={!module_finetunes} style={{ marginRight: 3 }} />
          {i18n.HELP.FINETUNES}
        </>}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxInsights =
    <NekoSettings title={<>{i18n.COMMON.INSIGHTS}</>}>
      <NekoCheckbox name="module_statistics" label={i18n.COMMON.ENABLE} value="1"
        checked={module_statistics} requirePro={true} isPro={isRegistered}
        description={i18n.COMMON.INSIGHTS_HELP}
        onChange={updateOption} />
      {!module_statistics && options?.limits?.enabled && (
        <NekoMessage variant="danger" small style={{ marginTop: 6 }}>
          {__( 'Your usage limits only apply while Insights is on. Turn it on to enforce them again.', 'ai-engine' )}
        </NekoMessage>
      )}
    </NekoSettings>;

  const jsxModeration =
    <NekoSettings title={<>{i18n.COMMON.MODERATION}</>}>
      <NekoCheckbox name="module_moderation" label={i18n.COMMON.ENABLE} value="1"
        checked={module_moderation}
        description={<><OpenAiIcon disabled={!module_moderation} style={{ marginRight: 3 }} />
          {i18n.COMMON.MODERATION_HELP}
        </>}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxTranscribe =
    <NekoSettings title={<>{i18n.COMMON.TRANSCRIPTION}</>}>
      <NekoCheckbox name="module_transcription" label={i18n.COMMON.ENABLE} value="1"
        checked={module_transcription}
        description={i18n.COMMON.TRANSCRIPTION_HELP}
        onChange={updateOption} />
    </NekoSettings>;

  const jsxKnowledge =
    <NekoSettings title={<>{i18n.COMMON.KNOWLEDGE}</>}>
      <NekoCheckbox name="module_embeddings" label={i18n.COMMON.ENABLE} value="1"
        checked={module_embeddings} requirePro={true}