package com.nativephp.jumpclient

import android.content.Context
import android.graphics.Typeface
import android.os.Handler
import android.os.Looper
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.text.font.FontFamily
import java.util.concurrent.Executors

/** Compose tracks each face individually, including reads from non-composable resolver helpers. */
internal object JumpPreviewFonts {
    private const val MAX_ENTRIES = 48
    private val main = Handler(Looper.getMainLooper())
    private val workers = Executors.newFixedThreadPool(2)
    private val entries = LinkedHashMap<String, Entry>(16, 0.75f, true)
    private var store: JumpFontStore? = null

    private class Entry(bundled: FontFamily?) {
        val family = mutableStateOf(bundled)
        val available = mutableStateOf(true)
        var loading = false
        var delayMs = 15_000L
    }

    // Cache creation touches the filesystem, so it must not hold the resolver lock.
    private val storeLock = Any()
    private fun cache(context: Context): JumpFontStore = synchronized(storeLock) {
        store ?: JumpFontStore(context.noBackupFilesDir.resolve("jump-fonts")).also { store = it }
    }

    @Synchronized
    fun resolve(context: Context, token: String, bundled: (String, Int) -> FontFamily?): FontFamily? {
        val face = JumpFontFace.parse(token) ?: return null
        val entry = entries[token] ?: run {
            if (entries.size >= MAX_ENTRIES) {
                val oldest = entries.entries.firstOrNull { !it.value.loading } ?: return null
                entries.remove(oldest.key)
            }
            val local = try { bundled(face.asset, face.weight) } catch (_: Exception) { null }
            Entry(local).also { entries[token] = it }
        }
        entry.family.value?.let { return it }
        if (!entry.available.value || entry.loading) return null
        entry.loading = true
        val app = context.applicationContext
        workers.execute {
            val loaded = try {
                cache(app).load(face) { file ->
                    Typeface.Builder(file).setWeight(face.weight).build()?.let { FontFamily(it) }
                }
            } catch (_: Exception) {
                null
            }
            main.post { complete(entry, loaded) }
        }
        return null
    }

    @Synchronized
    private fun complete(entry: Entry, family: FontFamily?) {
        entry.loading = false
        if (family != null) {
            entry.family.value = family
            return
        }
        // Only an active reader will start another request after the backoff.
        entry.available.value = false
        main.postDelayed({ entry.available.value = true }, entry.delayMs)
        entry.delayMs = (entry.delayMs * 2).coerceAtMost(300_000L)
    }
}
