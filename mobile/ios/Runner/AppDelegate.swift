import Flutter
import UIKit
import WebKit

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
    if let registrar = engineBridge.pluginRegistry.registrar(forPlugin: "XposHtmlPrinter") {
      HtmlPrinter.register(with: registrar)
    }
  }
}

/// Prints an HTML document (invoice A4 / 80mm, reports) with the iOS print sheet:
/// page preview (pinch to zoom), AirPrint printers, and Share → Save PDF / WhatsApp.
/// "sharePdf": the same document as a real PDF file (A4 pages or one 80mm roll) in the iOS share sheet
/// (Save to Files, WhatsApp, Mail, AirDrop…).
/// Uses its own hidden WKWebView, so the app's pages and their login are never touched.
final class HtmlPrinter: NSObject, WKNavigationDelegate {
  private var webView: WKWebView?
  private var jobName = "XPOS"
  private var sharing = false
  private var roll = false
  private var result: FlutterResult?
  private static var keep: [AnyObject] = []

  static func register(with registrar: FlutterPluginRegistrar) {
    let printer = HtmlPrinter()
    let channel = FlutterMethodChannel(name: "xpos/print", binaryMessenger: registrar.messenger())
    channel.setMethodCallHandler { call, result in
      guard call.method == "printHtml" || call.method == "sharePdf",
            let args = call.arguments as? [String: Any], let html = args["html"] as? String else {
        result(FlutterMethodNotImplemented)
        return
      }
      let base = (args["baseUrl"] as? String).flatMap { URL(string: $0) }
      printer.load(html, baseUrl: base, title: args["title"] as? String ?? "XPOS",
                   share: call.method == "sharePdf", roll: (args["format"] as? String ?? "a4") != "a4", result: result)
    }
    keep = [printer, channel] // alive for the app's lifetime
  }

  func load(_ html: String, baseUrl: URL?, title: String, share: Bool, roll: Bool, result: @escaping FlutterResult) {
    if webView != nil { finish(nil) } // a previous job that never finished
    // 80mm roll = 302 CSS px wide; A4 is laid out by the print formatter
    let wv = WKWebView(frame: CGRect(x: 0, y: 0, width: share && roll ? 302 : 820, height: 1160))
    wv.isHidden = true
    wv.navigationDelegate = self
    HtmlPrinter.keyWindow()?.addSubview(wv)
    webView = wv
    jobName = title
    sharing = share
    self.roll = roll
    self.result = result
    wv.loadHTMLString(html, baseURL: baseUrl)
  }

  func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
    // let images / fonts settle before the page is laid out for paper
    DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { [weak self] in
      guard let self = self else { return }
      if self.sharing { self.makePdf(webView) } else { self.present(webView) }
    }
  }

  // MARK: PDF + share sheet

  private func makePdf(_ wv: WKWebView) {
    if roll {
      // one continuous receipt page, as tall as the content
      wv.evaluateJavaScript("Math.ceil(document.documentElement.scrollHeight)") { [weak self] value, _ in
        let height = max(CGFloat((value as? NSNumber)?.doubleValue ?? 1160), 200)
        wv.frame = CGRect(x: 0, y: 0, width: 302, height: height)
        let config = WKPDFConfiguration()
        config.rect = CGRect(x: 0, y: 0, width: 302, height: height)
        wv.createPDF(configuration: config) { pdf in
          switch pdf {
          case .success(let data): self?.share(data)
          case .failure(let error): self?.finish(FlutterError(code: "pdf_failed", message: error.localizedDescription, details: nil))
          }
        }
      }
    } else {
      // A4 pages (12 mm margins, the same as the printed invoice)
      let renderer = PaperRenderer(paper: CGRect(x: 0, y: 0, width: 595.2, height: 841.8), margin: 34)
      renderer.addPrintFormatter(wv.viewPrintFormatter(), startingAtPageAt: 0)
      let pages = max(renderer.numberOfPages, 1)
      let data = UIGraphicsPDFRenderer(bounds: renderer.paperRect).pdfData { ctx in
        renderer.prepare(forDrawingPages: NSRange(location: 0, length: pages))
        for i in 0..<pages {
          ctx.beginPage()
          renderer.drawPage(at: i, in: ctx.pdfContextBounds)
        }
      }
      share(data)
    }
  }

  private func share(_ data: Data) {
    let name = jobName.components(separatedBy: CharacterSet(charactersIn: "/\\:?*\"<>|")).joined(separator: "-")
    let url = FileManager.default.temporaryDirectory.appendingPathComponent((name.isEmpty ? "XPOS" : name) + ".pdf")
    do {
      try data.write(to: url, options: .atomic)
    } catch {
      finish(FlutterError(code: "pdf_failed", message: error.localizedDescription, details: nil))
      return
    }
    guard var top = HtmlPrinter.keyWindow()?.rootViewController else {
      finish(FlutterError(code: "no_window", message: "no window", details: nil))
      return
    }
    while let next = top.presentedViewController { top = next }
    let sheet = UIActivityViewController(activityItems: [url], applicationActivities: nil)
    if let pop = sheet.popoverPresentationController { // iPad
      pop.sourceView = top.view
      pop.sourceRect = CGRect(x: top.view.bounds.midX, y: top.view.bounds.maxY - 60, width: 1, height: 1)
      pop.permittedArrowDirections = []
    }
    top.present(sheet, animated: true)
    finish(true)
  }

  func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
    finish(FlutterError(code: "load_failed", message: error.localizedDescription, details: nil))
  }

  func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
    finish(FlutterError(code: "load_failed", message: error.localizedDescription, details: nil))
  }

  private func present(_ wv: WKWebView) {
    let info = UIPrintInfo(dictionary: nil)
    info.outputType = .general
    info.jobName = jobName
    let controller = UIPrintInteractionController.shared
    controller.printInfo = info
    controller.printFormatter = wv.viewPrintFormatter()
    controller.present(animated: true) { [weak self] _, completed, error in
      if let error = error {
        self?.finish(FlutterError(code: "print_failed", message: error.localizedDescription, details: nil))
      } else {
        self?.finish(completed)
      }
    }
  }

  private func finish(_ value: Any?) {
    sharing = false
    webView?.navigationDelegate = nil
    webView?.removeFromSuperview()
    webView = nil
    result?(value)
    result = nil
  }

  static func keyWindow() -> UIWindow? {
    let windows = UIApplication.shared.connectedScenes
      .compactMap { $0 as? UIWindowScene }
      .flatMap { $0.windows }
    return windows.first(where: { $0.isKeyWindow }) ?? windows.first
  }
}

/// Fixed paper size for turning a web page into PDF pages.
final class PaperRenderer: UIPrintPageRenderer {
  private let paper: CGRect
  private let margin: CGFloat

  init(paper: CGRect, margin: CGFloat) {
    self.paper = paper
    self.margin = margin
    super.init()
  }

  override var paperRect: CGRect { paper }
  override var printableRect: CGRect { paper.insetBy(dx: margin, dy: margin) }
}
