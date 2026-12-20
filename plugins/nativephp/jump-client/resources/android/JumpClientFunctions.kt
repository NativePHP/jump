package com.nativephp.jumpclient

import android.graphics.Bitmap
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.util.Base64
import android.util.Log
import android.view.PixelCopy
import android.view.WindowManager
import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.network.JumpWebViewSession
import com.nativephp.mobile.ui.nativerender.NativeUIBridge
import com.nativephp.mobile.ui.nativerender.NativeUINode
import java.io.ByteArrayOutputStream
import java.util.concurrent.CompletableFuture
import java.util.concurrent.TimeUnit

/**
 * Functions for running a Jump session against a `native:jump` dev server.
 * Namespace: "JumpClient.*"
 */
object JumpClientFunctions {

    private const val TAG = "JumpClientFunctions"

    /** The local PHP preview requests this image before opening the feedback sheet.
     * No storage or screen recording permission, file, or automatic upload is involved.
     */
    class Dictate(private val activity: FragmentActivity) : BridgeFunction {
        companion object {
            private var session = ""
            private var listening = false
            private var text = ""

            @Synchronized
            private fun finish(id: String, transcript: String) {
                if (id != session) return
                listening = false
                text = transcript.take(2000)
            }
        }

        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val id = parameters["id"] as? String ?: return emptyMap()
            if (id.length != 20 || JumpBridgeRelay.isConnected || JumpElementRuntime.isActive ||
                JumpWebViewSession.isActive || !NativeUIBridge.isActive.value) return emptyMap()
            synchronized(Companion) {
                if (parameters["action"] == "start") {
                    session = id
                    listening = true
                    text = ""
                    activity.runOnUiThread {
                        try {
                            val intent = android.content.Intent(android.speech.RecognizerIntent.ACTION_RECOGNIZE_SPEECH)
                                .putExtra(android.speech.RecognizerIntent.EXTRA_LANGUAGE_MODEL,
                                    android.speech.RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
                                .putExtra(android.speech.RecognizerIntent.EXTRA_PROMPT, "Describe your app or change")
                            val contract = androidx.activity.result.contract.ActivityResultContracts.StartActivityForResult()
                            val key = "jump.voice.$id"
                            var launcher: androidx.activity.result.ActivityResultLauncher<android.content.Intent>? = null
                            launcher = activity.activityResultRegistry.register(key, contract) { result ->
                                val words = result.data?.getStringArrayListExtra(android.speech.RecognizerIntent.EXTRA_RESULTS)
                                finish(id, words?.firstOrNull().orEmpty())
                                launcher?.unregister()
                            }
                            try {
                                launcher.launch(intent)
                            } catch (e: Exception) {
                                launcher.unregister()
                                finish(id, "")
                            }
                        } catch (e: Exception) {
                            finish(id, "")
                        }
                    }
                }
                if (id != session) return emptyMap()
                if (parameters["action"] == "cancel" || parameters["action"] == "stop") finish(id, "")
                if (listening) return mapOf("state" to "listening")
                val result = text
                text = ""
                session = ""
                return mapOf("state" to "done", "text" to result)
            }
        }
    }

    class CapturePreview(private val activity: FragmentActivity) : BridgeFunction {
        companion object {
            private data class Press(val callback: Int, val node: Int, val screen: Int, val time: Long)
            private var lastPress: Press? = null

            private fun localPreview() = NativeUIBridge.isActive.value && !JumpBridgeRelay.isConnected &&
                !JumpElementRuntime.isActive && !JumpWebViewSession.isActive

            // Called by the shell before delivering the press to the PHP event loop.
            fun recordPress(callbackId: Int, nodeId: Int) {
                if (Looper.myLooper() != Looper.getMainLooper()) return
                lastPress = if (localPreview() && callbackId != 0) {
                    Press(callbackId, nodeId, NativeUIBridge.screenKey.intValue, SystemClock.elapsedRealtime())
                } else null
            }

            private fun matches(node: NativeUINode, press: Press): Boolean {
                if (node.id == press.node && node.onPress == press.callback &&
                    node.type == "pressable" && node.props.getString("ref", "") == "supernative-capture-preview"
                ) return true
                return node.children.any { matches(it, press) }
            }
        }

        private val main = Handler(Looper.getMainLooper())

        private fun permitted(press: Press): Boolean {
            val root = NativeUIBridge.currentTree.value?.root ?: return false
            return localPreview() && SystemClock.elapsedRealtime() - press.time <= 3000 &&
                NativeUIBridge.screenKey.intValue == press.screen && !activity.isFinishing &&
                !activity.isDestroyed && activity.hasWindowFocus() &&
                (activity.window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE) == 0 &&
                matches(root, press)
        }

        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            // The local PHP bridge runs off the UI thread. Never block the main looper.
            if (parameters.isNotEmpty() || Looper.myLooper() == Looper.getMainLooper()) return emptyMap()
            val result = CompletableFuture<Bitmap?>()
            main.post {
                val press = lastPress
                lastPress = null
                val view = activity.window.decorView
                if (press == null || !permitted(press) || view.width < 1 || view.height < 1 || result.isDone) {
                    result.complete(null)
                    return@post
                }
                val scale = minOf(1.0, 1600.0 / maxOf(view.width, view.height))
                val bitmap = Bitmap.createBitmap(
                    maxOf(1, (view.width * scale).toInt()), maxOf(1, (view.height * scale).toInt()), Bitmap.Config.ARGB_8888
                )
                try {
                    PixelCopy.request(activity.window, bitmap, { status ->
                        val valid = status == PixelCopy.SUCCESS && permitted(press)
                        if (!result.complete(if (valid) bitmap else null) || !valid) bitmap.recycle()
                    }, main)
                } catch (_: IllegalArgumentException) {
                    // The window can disappear between the focus check and the copy.
                    bitmap.recycle()
                    result.complete(null)
                }
            }

            val bitmap = try {
                result.get(1, TimeUnit.SECONDS)
            } catch (_: java.util.concurrent.TimeoutException) {
                result.cancel(false)
                null
            } ?: return emptyMap()
            try {
                val output = ByteArrayOutputStream()
                for (quality in listOf(82, 65, 45)) {
                    output.reset()
                    if (bitmap.compress(Bitmap.CompressFormat.JPEG, quality, output) && output.size() <= 1_048_576) {
                        return mapOf("jpeg" to Base64.encodeToString(output.toByteArray(), Base64.NO_WRAP))
                    }
                }
                return emptyMap()
            } finally {
                bitmap.recycle()
            }
        }
    }

    // MARK: - JumpClient.Connect

    /**
     * Connect to a dev server by host + port. Drives [JumpBridgeRelay], which
     * opens the WebSocket to the dev server and streams its native UI into
     * `NativeUIBridge` (rendered in place by the shell's existing renderers).
     * Mirrors iOS `JumpClientFunctions.Connect`.
     */
    class Connect(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val host = parameters["host"] as? String
            val port = parameters["port"] as? String
            if (host == null || port == null) {
                Log.e(TAG, "❌ JumpClient.Connect missing host/port: $parameters")
                return emptyMap()
            }
            Log.i(TAG, "🔌 JumpClient.Connect → $host:$port")
            Handler(Looper.getMainLooper()).post {
                EscapeHatchGesture.install(activity)
                // Activity is threaded through for the webview-forward swap
                // (MainActivity.jumpWebViewSwap) when the remote is a
                // WebView app.
                JumpBridgeRelay.connect(host, port, activity)
            }
            return emptyMap()
        }
    }
}
