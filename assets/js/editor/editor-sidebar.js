/**
 * The AudioLinter sidebar in the block editor.
 *
 * The panel is server-rendered once into #audiolinter-editor-panel-holder
 * (EditorPanel::renderBlockEditorPanel) and driven by admin-audiolinter.js. This
 * file only gives it a home: while the sidebar is open, the panel node sits
 * inside it; when the sidebar closes, the node goes back to the hidden holder.
 * It is the same node throughout, so a running analysis, a picked file or a
 * fresh result survive closing and reopening the sidebar.
 *
 * In the "Post" tab, where the meta box used to be, a short panel points to
 * the sidebar. The first time someone opens the block editor after updating,
 * the sidebar opens once by itself so the moved panel is not lost.
 *
 * Plain JS with wp.element (no build step).
 */
(function (wp) {
  "use strict";

  if (!wp || !wp.plugins || !wp.element || !wp.data) {
    return;
  }

  var el = wp.element.createElement;
  var useRef = wp.element.useRef;
  var useEffect = wp.element.useEffect;
  var Fragment = wp.element.Fragment;
  var __ = wp.i18n.__;

  // wp.editor since WordPress 6.6, wp.editPost before (deprecated there).
  var slots = wp.editor && wp.editor.PluginSidebar ? wp.editor : wp.editPost;
  if (!slots || !slots.PluginSidebar) {
    return;
  }

  var PLUGIN = "audiolinter";
  var SIDEBAR = "audiolinter-panel";
  var SIDEBAR_ID = PLUGIN + "/" + SIDEBAR;
  var PREFERENCE_SCOPE = "audiolinter";
  var PREFERENCE_INTRODUCED = "sidebarIntroduced";
  var POINTER = "audiolinter-pointer";
  var POINTER_ID = PLUGIN + "/" + POINTER;

  var findHolder = function () {
    return document.getElementById("audiolinter-editor-panel-holder");
  };

  var findPanel = function () {
    return document.querySelector(".audiolinter-meta-box");
  };

  var openSidebar = function () {
    var editPost = wp.data.dispatch("core/edit-post");
    if (editPost && typeof editPost.openGeneralSidebar === "function") {
      editPost.openGeneralSidebar(SIDEBAR_ID);
      return;
    }
    var area = wp.data.dispatch("core/interface");
    if (area && typeof area.enableComplementaryArea === "function") {
      area.enableComplementaryArea("core", SIDEBAR_ID);
    }
  };

  var PanelHost = function () {
    var hostRef = useRef(null);

    useEffect(function () {
      var host = hostRef.current;
      var panel = findPanel();
      if (!host || !panel) {
        return undefined;
      }
      host.appendChild(panel);
      return function () {
        var holder = findHolder();
        if (holder) {
          holder.appendChild(panel);
        }
      };
    }, []);

    return el("div", { ref: hostRef, className: "audiolinter-sidebar-host" });
  };

  var Pointer = function () {
    return el(
      "div",
      { className: "audiolinter-sidebar-pointer" },
      el(
        "p",
        null,
        __("Loudness check, history and fix are in the AudioLinter sidebar.", "audiolinter")
      ),
      el(
        wp.components.Button,
        { variant: "secondary", onClick: openSidebar },
        __("Open AudioLinter", "audiolinter")
      )
    );
  };

  // Plugin panels in the Post tab start collapsed; this one is only useful
  // open. The open state lives in core/editor since 6.6, core/edit-post before.
  var expandPointer = function () {
    var stores = ["core/editor", "core/edit-post"];
    for (var i = 0; i < stores.length; i += 1) {
      var select = wp.data.select(stores[i]);
      var dispatch = wp.data.dispatch(stores[i]);
      if (select && dispatch && typeof select.isEditorPanelOpened === "function" &&
          typeof dispatch.toggleEditorPanelOpened === "function") {
        if (!select.isEditorPanelOpened(POINTER_ID)) {
          dispatch.toggleEditorPanelOpened(POINTER_ID);
        }
        return;
      }
    }
  };

  // Opens the sidebar once per user, the first time the editor loads after
  // the panel moved here. Without the preferences store nothing happens.
  var introduceOnce = function () {
    var preferences = wp.data.select("core/preferences");
    var setPreference = wp.data.dispatch("core/preferences");
    if (!preferences || !setPreference || typeof preferences.get !== "function") {
      return;
    }
    if (preferences.get(PREFERENCE_SCOPE, PREFERENCE_INTRODUCED)) {
      return;
    }
    // On a phone the sidebar covers the whole editor; the pointer is enough.
    if (window.matchMedia && window.matchMedia("(max-width: 781px)").matches) {
      return;
    }
    expandPointer();
    // Plugin effects run before the editor layout restores its own sidebar
    // choice, which would close ours again straight away. The preference is
    // only spent once the sidebar is really open.
    window.setTimeout(function () {
      openSidebar();
      var area = wp.data.select("core/interface");
      if (area && area.getActiveComplementaryArea("core") === SIDEBAR_ID) {
        setPreference.set(PREFERENCE_SCOPE, PREFERENCE_INTRODUCED, true);
      }
    }, 0);
  };

  var AudioLinterSidebar = function () {
    useEffect(introduceOnce, []);

    var title = __("AudioLinter QC", "audiolinter");
    var children = [
      el(slots.PluginSidebarMoreMenuItem, { key: "menu", target: SIDEBAR, icon: "chart-line" }, title),
      el(slots.PluginSidebar, { key: "sidebar", name: SIDEBAR, title: title, icon: "chart-line" }, el(PanelHost)),
    ];
    if (slots.PluginDocumentSettingPanel) {
      children.push(
        el(
          slots.PluginDocumentSettingPanel,
          { key: "pointer", name: POINTER, title: title },
          el(Pointer)
        )
      );
    }
    return el(Fragment, null, children);
  };

  if (!findPanel()) {
    return;
  }

  wp.plugins.registerPlugin(PLUGIN, { render: AudioLinterSidebar });
})(window.wp);
