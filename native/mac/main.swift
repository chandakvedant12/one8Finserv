// Curative Care for Mac. The screens, sign-in and records are the clinic's own, on the clinic's server;
// this app gives them their own window and does what a web view cannot: choose a file, save a file,
// print, confirm, and hand links such as WhatsApp to the right app.
import Cocoa
import WebKit

let env = ProcessInfo.processInfo.environment
let startURL: URL = {
    #if TESTING
    if let s = env["CC_URL"], let u = URL(string: s) { return u }
    #endif
    return URL(string: "https://one8finserv.com/curativecare/")!
}()

let bridge = """
window.CCNative = {
  save: function (name, data) { window.webkit.messageHandlers.cc.postMessage({ what: 'save', name: name, data: data }); },
  print: function () { window.webkit.messageHandlers.cc.postMessage({ what: 'print' }); }
};
"""

final class AppDelegate: NSObject, NSApplicationDelegate, WKNavigationDelegate, WKUIDelegate, WKScriptMessageHandler {
    var window: NSWindow!
    var web: WKWebView!
    var testStarted = false
    var testPending: DispatchWorkItem?

    func applicationDidFinishLaunching(_ note: Notification) {
        let config = WKWebViewConfiguration()
        config.websiteDataStore = .default()
        config.applicationNameForUserAgent = "CurativeCareApp/1.0"
        config.userContentController.addUserScript(WKUserScript(source: bridge, injectionTime: .atDocumentStart, forMainFrameOnly: true))
        config.userContentController.add(self, name: "cc")
        web = WKWebView(frame: NSRect(x: 0, y: 0, width: 1280, height: 820), configuration: config)
        web.navigationDelegate = self
        web.uiDelegate = self
        web.allowsBackForwardNavigationGestures = true

        window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 1280, height: 820),
                          styleMask: [.titled, .closable, .miniaturizable, .resizable], backing: .buffered, defer: false)
        window.title = "Curative Care"
        window.minSize = NSSize(width: 420, height: 560)
        window.contentView = web
        window.center()
        window.setFrameAutosaveName("main")
        window.isReleasedWhenClosed = false
        window.makeKeyAndOrderFront(nil)
        NSApp.activate(ignoringOtherApps: true)
        web.load(URLRequest(url: startURL))
        #if TESTING
        print("TEST launched, loading \(startURL)")
        // never hang the build: say where it got to, take the picture and quit
        DispatchQueue.main.asyncAfter(deadline: .now() + 90) { print("TEST FAILED gave up waiting"); self.snapshot() }
        #endif
    }

    func applicationShouldTerminateAfterLastWindowClosed(_ app: NSApplication) -> Bool { true }

    func isOurs(_ u: URL) -> Bool {
        let folder = startURL.path   // "/curativecare"
        return u.scheme == startURL.scheme && u.host == startURL.host && u.port == startURL.port && (u.path == folder || u.path.hasPrefix(folder + "/"))
    }

    // MARK: moving between pages
    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction, decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        guard let u = action.request.url else { decisionHandler(.cancel); return }
        #if TESTING
        print("TEST navigation type \(action.navigationType.rawValue) to \(u.scheme ?? "")://\(u.host ?? "")\(u.path)")
        #endif
        if u.scheme == "about" || isOurs(u) { decisionHandler(.allow); return }
        if action.targetFrame?.isMainFrame ?? true, ["https", "http", "tel", "mailto", "whatsapp"].contains(u.scheme ?? "") {
            NSWorkspace.shared.open(u)
        }
        decisionHandler(.cancel)
    }

    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration, for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if let u = action.request.url { if isOurs(u) { webView.load(action.request) } else { NSWorkspace.shared.open(u) } }
        return nil
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        #if TESTING
        print("TEST load failed \(error.localizedDescription)")
        #endif
        if (error as NSError).code == NSURLErrorCancelled { return }
        let page = """
        <meta name=viewport content='width=device-width,initial-scale=1'>
        <body style='font-family:-apple-system,sans-serif;background:#E9EEF2;color:#17293A;padding:60px 24px;text-align:center'>
        <h2>No connection</h2><p>Curative Care keeps your records on your server, so it needs the internet to open.</p>
        <p><a href='\(startURL.absoluteString)' style='display:inline-block;background:#1F5C8E;color:#fff;padding:12px 26px;border-radius:8px;text-decoration:none'>Try again</a></p></body>
        """
        webView.loadHTMLString(page, baseURL: nil)
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        #if TESTING
        print("TEST web process ended, loading again")
        #endif
        webView.load(URLRequest(url: startURL))
    }

    // MARK: dialogs and file choosing
    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping () -> Void) {
        #if TESTING
        print("TEST alert: \(message)")
        #endif
        let a = NSAlert(); a.messageText = message; a.addButton(withTitle: "OK")
        a.beginSheetModal(for: window) { _ in completionHandler() }
    }

    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (Bool) -> Void) {
        #if TESTING
        print("TEST confirm: \(message)")
        #endif
        let a = NSAlert(); a.messageText = message; a.addButton(withTitle: "OK"); a.addButton(withTitle: "Cancel")
        a.beginSheetModal(for: window) { completionHandler($0 == .alertFirstButtonReturn) }
    }

    func webView(_ webView: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping ([URL]?) -> Void) {
        let panel = NSOpenPanel()
        panel.canChooseFiles = true
        panel.canChooseDirectories = false
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.beginSheetModal(for: window) { completionHandler($0 == .OK ? panel.urls : nil) }
    }

    // MARK: saving and printing, asked for by the page
    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.frameInfo.isMainFrame, let u = message.frameInfo.request.url, isOurs(u),
              let body = message.body as? [String: Any], let what = body["what"] as? String else { return }
        #if TESTING
        if what == "log" { print("TEST step \(body["text"] as? String ?? "")") }
        #endif
        if what == "print" { printPage() }
        if what == "save", let name = body["name"] as? String, let data = body["data"] as? String { save(name: name, dataURL: data) }
    }

    func save(name: String, dataURL: String) {
        guard dataURL.hasPrefix("data:"), let comma = dataURL.firstIndex(of: ",") else { return }
        let head = dataURL[dataURL.startIndex..<comma]
        let rest = String(dataURL[dataURL.index(after: comma)...])
        let bytes = head.hasSuffix(";base64") ? Data(base64Encoded: rest) : rest.removingPercentEncoding?.data(using: .utf8)
        guard let content = bytes else { return }
        let safe = (name as NSString).lastPathComponent
        #if TESTING
        if let dir = env["CC_SAVE_DIR"] {
            try? content.write(to: URL(fileURLWithPath: dir).appendingPathComponent(safe))
            return
        }
        #endif
        let panel = NSSavePanel()
        panel.nameFieldStringValue = safe
        panel.beginSheetModal(for: window) { answer in
            guard answer == .OK, let target = panel.url else { return }
            do { try content.write(to: target) }
            catch { let a = NSAlert(); a.messageText = "Could not save the file"; a.runModal() }
        }
    }

    @objc func printPage() {
        #if TESTING
        if env["CC_SAVE_DIR"] != nil { print("TEST print asked"); return }
        #endif
        let info = NSPrintInfo.shared
        info.horizontalPagination = .fit
        info.verticalPagination = .automatic
        let op = web.printOperation(with: info)
        op.view?.frame = web.bounds
        op.runModal(for: window, delegate: nil, didRun: nil, contextInfo: nil)
    }

    @objc func reload() { web.load(URLRequest(url: startURL)) }
    @objc func back() { if web.canGoBack { web.goBack() } }

    #if TESTING
    // the automated test: run a script inside the page, print what it says, take a picture, quit
    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        print("TEST page loaded \(webView.url?.absoluteString ?? "")")
        guard !testStarted, let path = env["CC_TEST_JS"], let script = try? String(contentsOfFile: path, encoding: .utf8) else { return }
        // run once the page has stayed put for a while
        testPending?.cancel()
        let work = DispatchWorkItem {
            self.testStarted = true
            let args: [String: Any] = ["password": env["CC_PASS"] ?? ""]
            webView.callAsyncJavaScript(script, arguments: args, in: nil, in: .page) { result in
                switch result {
                case .success(let value): print("TEST RESULT \(value)")
                case .failure(let error): print("TEST FAILED \(error)")
                }
                self.snapshot()
            }
        }
        testPending = work
        DispatchQueue.main.asyncAfter(deadline: .now() + 8, execute: work)
    }

    func snapshot() {
        web.takeSnapshot(with: nil) { image, _ in
            if let path = env["CC_SNAPSHOT"], let tiff = image?.tiffRepresentation, let rep = NSBitmapImageRep(data: tiff),
               let png = rep.representation(using: .png, properties: [:]) {
                try? png.write(to: URL(fileURLWithPath: path))
            }
            fflush(stdout)
            exit(0)
        }
    }
    #endif
}

func makeMenu(_ delegate: AppDelegate) -> NSMenu {
    let main = NSMenu()
    func submenu(_ title: String, _ items: [NSMenuItem]) {
        let holder = NSMenuItem(); main.addItem(holder)
        let menu = NSMenu(title: title); items.forEach { menu.addItem($0) }; holder.submenu = menu
    }
    func item(_ title: String, _ action: Selector?, _ key: String, _ target: AnyObject? = nil) -> NSMenuItem {
        let i = NSMenuItem(title: title, action: action, keyEquivalent: key); i.target = target; return i
    }
    submenu("Curative Care", [
        item("About Curative Care", #selector(NSApplication.orderFrontStandardAboutPanel(_:)), ""),
        NSMenuItem.separator(),
        item("Hide Curative Care", #selector(NSApplication.hide(_:)), "h"),
        item("Quit Curative Care", #selector(NSApplication.terminate(_:)), "q")
    ])
    submenu("File", [
        item("Print…", #selector(AppDelegate.printPage), "p", delegate),
        item("Close Window", #selector(NSWindow.performClose(_:)), "w")
    ])
    submenu("Edit", [
        item("Undo", Selector(("undo:")), "z"), item("Redo", Selector(("redo:")), "Z"), NSMenuItem.separator(),
        item("Cut", #selector(NSText.cut(_:)), "x"), item("Copy", #selector(NSText.copy(_:)), "c"),
        item("Paste", #selector(NSText.paste(_:)), "v"), item("Select All", #selector(NSText.selectAll(_:)), "a")
    ])
    submenu("View", [
        item("Back", #selector(AppDelegate.back), "[", delegate),
        item("Reload", #selector(AppDelegate.reload), "r", delegate),
        item("Enter Full Screen", #selector(NSWindow.toggleFullScreen(_:)), "f")
    ])
    submenu("Window", [item("Minimise", #selector(NSWindow.performMiniaturize(_:)), "m"), item("Zoom", #selector(NSWindow.performZoom(_:)), "")])
    return main
}

#if TESTING
setbuf(stdout, nil)   // so what was said is kept even if the test has to be stopped
print("TEST start")
#endif
let app = NSApplication.shared
let delegate = AppDelegate()
app.delegate = delegate
app.setActivationPolicy(.regular)
app.mainMenu = makeMenu(delegate)
app.run()
