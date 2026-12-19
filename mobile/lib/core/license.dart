import 'package:flutter/foundation.dart';

/// Kill-switch state read from the server (GET /license/status, or any 423).
/// A lock only stops operations in the UI; nothing local is cleared or deleted.
class LicenseState extends ChangeNotifier {
  bool _locked = false;
  String? _reason;

  bool get locked => _locked;
  String? get reason => _reason;

  void lock(String? reason) {
    _locked = true;
    _reason = reason;
    notifyListeners();
  }

  void unlock() {
    _locked = false;
    _reason = null;
    notifyListeners();
  }
}

final license = LicenseState();
