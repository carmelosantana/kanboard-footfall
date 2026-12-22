// Footfall app SDK for Android and the JVM. MIT licence. No dependencies.
// Events wait in memory only and go out in batches of 25. Nothing identifies the person across launches.

package app.footfall

import java.net.HttpURLConnection
import java.net.URL
import java.util.Locale
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.TimeUnit

object Footfall {
    private val executor = Executors.newSingleThreadScheduledExecutor { r -> Thread(r, "footfall").apply { isDaemon = true } }
    private val events = ArrayDeque<String>()
    private var endpoint: URL? = null
    private var appKey = ""
    private var system = ""
    private var current = "/"
    private var timer: ScheduledFuture<*>? = null
    private var failures = 0
    private var retryAt = 0L

    /**
     * Starts sending with an empty queue. On Android pass BuildConfig.VERSION_NAME, "Android", Build.VERSION.RELEASE, Build.MODEL and
     * BuildConfig.DEBUG.
     */
    @JvmStatic
    @JvmOverloads
    fun start(endpoint: String, appKey: String, appVersion: String = "", os: String = "Android", osVersion: String = "", model: String = "", debug: Boolean = false) {
        executor.execute {
            reset()
            this.endpoint = URL(endpoint)
            this.appKey = appKey
            this.system = "{\"appVersion\":${json(appVersion)},\"os\":${json(os)},\"osVersion\":${json(osVersion)}," +
                "\"model\":${json(model)},\"locale\":${json(Locale.getDefault().toLanguageTag())},\"debug\":$debug}"
            timer = executor.scheduleWithFixedDelay({ if (failures == 0 || System.nanoTime() - retryAt >= 0) send() }, 10, 10, TimeUnit.SECONDS)
        }
    }

    /** A screen view, such as "/home" or "settings". */
    @JvmStatic
    fun screen(name: String) {
        if (name.isEmpty()) return
        executor.execute {
            current = "/" + name.trimStart('/')
            push("{\"type\":\"screen\",\"name\":${json(current)},\"ts\":${System.currentTimeMillis()}}")
        }
    }

    /** A named event on the current screen. Values are strings, numbers or booleans. */
    @JvmStatic
    @JvmOverloads
    fun event(name: String, props: Map<String, Any?> = emptyMap()) {
        if (name.isEmpty()) return
        val pairs = props.entries.mapNotNull { (key, value) ->
            when (value) {
                is String -> "${json(key)}:${json(value.take(500))}"
                is Boolean -> "${json(key)}:$value"
                is Number -> if (value.toDouble().isFinite()) "${json(key)}:$value" else null
                else -> null
            }
        }.take(30)
        executor.execute {
            push("{\"type\":\"event\",\"name\":${json(name)},\"screen\":${json(current)},\"props\":{${pairs.joinToString(",")}},\"ts\":${System.currentTimeMillis()}}")
        }
    }

    /** Sends what is queued now, for example from onStop(). */
    @JvmStatic
    fun flush() = executor.execute { send() }

    /** Stops sending and empties the queue. */
    @JvmStatic
    fun stop() = executor.execute { reset() }

    private fun reset() {
        timer?.cancel(false)
        timer = null
        endpoint = null
        events.clear()
        current = "/"
        failures = 0
    }

    private fun push(event: String) {
        if (endpoint == null) return
        events.addLast(event)
        while (events.size > 500) events.removeFirst()
        if (events.size >= 25 && failures == 0) send()
    }

    /**
     * 429, 5xx and network errors keep the batch and wait 10 seconds, then twice as long after each further failure,
     * up to 5 minutes; any other reply removes it.
     */
    private fun send() {
        val url = endpoint ?: return
        while (events.isNotEmpty()) {
            val batch = events.take(25)
            val status = try {
                val connection = url.openConnection() as HttpURLConnection
                connection.requestMethod = "POST"
                connection.doOutput = true
                connection.connectTimeout = 10000
                connection.readTimeout = 10000
                connection.setRequestProperty("Content-Type", "application/json")
                connection.setRequestProperty("App-Key", appKey)
                val body = "{\"system\":$system,\"events\":[${batch.joinToString(",")}]}".toByteArray()
                // Without a fixed length, Java resends a POST by itself when the connection drops.
                connection.setFixedLengthStreamingMode(body.size)
                connection.outputStream.use { it.write(body) }
                connection.responseCode.also { connection.disconnect() }
            } catch (e: Exception) {
                0
            }
            if (status == 0 || status == 429 || status >= 500) {
                // A second early, so the timer's own drift does not cost another ten.
                val wait = if (failures < 5) 10L shl failures else 300L
                failures++
                retryAt = System.nanoTime() + TimeUnit.SECONDS.toNanos(wait - 1)
                return
            }
            failures = 0
            repeat(batch.size) { events.removeFirst() }
        }
    }

    private fun json(value: String): String {
        val out = StringBuilder("\"")
        for (c in value) {
            when {
                c == '"' -> out.append("\\\"")
                c == '\\' -> out.append("\\\\")
                c < ' ' -> out.append(String.format("\\u%04x", c.code))
                else -> out.append(c)
            }
        }
        return out.append('"').toString()
    }
}
