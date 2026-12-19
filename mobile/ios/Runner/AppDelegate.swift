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
/// Uses its own hidden WKWebView, so the app's pages and their login are never touched.
final class HtmlPrinter: NSObject, WKNavigationDelegate {
  private var webView: WKWebView?
  private var jobName = "XPOS"
  private var result: FlutterResult?
  private static var keep: [AnyObject] = []

  static func register(with registrar: FlutterPluginRegistrar) {
    let printer = HtmlPrinter()
    let channel = FlutterMethodChannel(name: "xpos/print", binaryMessenger: registrar.messenger())
    channel.setMethodCallHandler { call, result in
      guard call.method == "printHtml", let args = call.arguments as? [String: Any], let html = args["html"] as? String else {
        result(FlutterMethodNotImplemented)
        return
      }
      let base = (args["baseUrl"] as? String).flatMap { URL(string: $0) }
      printer.printHtml(html, baseUrl: base, title: args["title"] as? String ?? "XPOS", result: result)
    }
    keep = [printer, channel] // alive for the app's lifetime
  }

  func printHtml(_ html: String, baseUrl: URL?, title: String, result: @escaping FlutterResult) {
    if webView != nil { finish(nil) } // a previous job that never finished
    let wv = WKWebView(frame: CGRect(x: 0, y: 0, width: 820, height: 1160))
    wv.isHidden = true
    wv.navigationDelegate = self
    HtmlPrinter.keyWindow()?.addSubview(wv)
    webView = wv
    jobName = title
    self.result = result
    wv.loadHTMLString(html, baseURL: baseUrl)
  }

  func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
    // let images / fonts settle before the page is laid out for paper
    DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { [weak self] in
      self?.present(webView)
    }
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
